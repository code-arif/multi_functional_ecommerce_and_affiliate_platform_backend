<?php

namespace Modules\Payments\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\Core\Traits\ApiResponse;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Models\PaymentWebhookEvent;
use Modules\Payments\Services\PaymentService;
use Modules\Payments\Services\PaymentWebhookVerifier;
use Modules\Payments\Services\WebhookResult;
use Throwable;

/**
 * Provider-facing payment callbacks.
 *
 * Two entry points share one pipeline:
 *  - `POST /payments/webhook/{provider}` — the asynchronous IPN/webhook.
 *  - `GET|POST /payments/return/{outcome}` — the browser landing page after a
 *    hosted checkout, which also settles the payment when the provider includes
 *    a verifiable reference (the fallback when the IPN is delayed or blocked).
 *
 * Every accepted callback is persisted to `payment_webhook_events` under the
 * unique `(provider, event_id)` key before any state change, so a replay is a
 * no-op with `200` and the same event is never applied twice.
 */
class PaymentWebhookController
{
    use ApiResponse;

    public function __construct(private PaymentService $paymentService)
    {
    }

    /**
     * Receive an asynchronous provider callback.
     */
    public function handle(Request $request, string $provider): JsonResponse
    {
        $verifier = $this->verifierFor($provider);

        if (! $verifier) {
            return $this->errorResponse('Unknown payment provider.', null, 404);
        }

        $result = $verifier->verifyWebhook(
            $request->all(),
            $request->getContent(),
            $request->headers->all()
        );

        if (! $result->valid) {
            Log::channel('payments')->warning('Rejected payment webhook', [
                'provider' => strtolower($provider),
                'event_id' => $result->eventId,
                'ip'       => $request->ip(),
                'reason'   => $result->message,
            ]);

            return $this->errorResponse($result->message ?: 'Invalid signature.', null, 400);
        }

        return $this->record($provider, $result);
    }

    /**
     * Browser return from a hosted gateway (SSLCommerz success / fail / cancel).
     */
    public function handleReturn(Request $request, string $outcome): JsonResponse|RedirectResponse
    {
        $payment = $this->paymentFromPayload($request->all());
        $provider = (string) ($payment?->gateway ?: $request->query('provider', 'sslcommerz'));

        $appliedStatus = null;
        $verifier = $this->verifierFor($provider);

        if ($verifier) {
            $result = $verifier->verifyWebhook(
                $request->all(),
                $request->getContent(),
                $request->headers->all()
            );

            // An unverified return (no val_id / bad signature) must never mutate
            // money state — it only tells the browser where to go back to.
            if ($result->valid) {
                $appliedStatus = $this->record($provider, $result)->getData(true)['data']['status'] ?? null;
            }
        }

        $order = $payment?->order;
        $status = match ($appliedStatus) {
            PaymentWebhookEvent::STATUS_PROCESSED => 'success',
            PaymentWebhookEvent::STATUS_DISPUTED  => 'disputed',
            PaymentWebhookEvent::STATUS_FAILED    => 'failed',
            'duplicate'                           => 'success',
            default                               => $outcome,
        };

        // The API group force-negotiates JSON, so the browser landing page is
        // chosen explicitly (`?format=json`) rather than by Accept header.
        if ($request->query('format') === 'json') {
            return $this->successResponse([
                'status'       => $status,
                'order_uuid'   => $order?->uuid,
                'order_number' => $order?->order_number,
            ], 'ok');
        }

        $frontend = rtrim((string) config('ecommerce.frontend_url'), '/');

        return redirect()->away($frontend . '/checkout/return?' . http_build_query(array_filter([
            'status' => $status,
            'order'  => $order?->order_number ?? $order?->uuid,
        ])));
    }

    /**
     * Persist the callback once, then apply it through the payment state machine.
     */
    private function record(string $provider, WebhookResult $result): JsonResponse
    {
        $provider = strtolower(trim($provider));

        $event = PaymentWebhookEvent::firstOrCreate(
            ['provider' => $provider, 'event_id' => $result->eventId],
            [
                'event_type'      => $result->eventType,
                'signature_valid' => true,
                'payload'         => $this->scrub($result->raw ?: []),
                'status'          => PaymentWebhookEvent::STATUS_RECEIVED,
            ]
        );

        if (! $event->wasRecentlyCreated) {
            // `received` means an earlier delivery was persisted but its processing
            // did not finish (the provider got a 5xx), so this delivery retries it.
            if ($event->status !== PaymentWebhookEvent::STATUS_RECEIVED) {
                // A replay of a no-op event is itself a duplicate; a settled outcome
                // (processed / failed / disputed) is never rewritten, so history stays.
                if ($event->status === PaymentWebhookEvent::STATUS_IGNORED) {
                    $event->update([
                        'status'       => PaymentWebhookEvent::STATUS_DUPLICATE,
                        'processed_at' => now(),
                    ]);
                }

                Log::channel('payments')->info('Duplicate payment webhook ignored', [
                    'provider' => $provider,
                    'event_id' => $result->eventId,
                    'status'   => $event->status,
                ]);

                return $this->successResponse([
                    'status'     => 'duplicate',
                    'event_uuid' => $event->uuid,
                ], 'ok');
            }
        }

        $applied = $this->paymentService->handleGatewayCallback($result);
        $payment = $applied['payment'] ?? null;
        $order   = $applied['order'] ?? null;

        $status = match ($applied['status'] ?? 'ignored') {
            'processed' => PaymentWebhookEvent::STATUS_PROCESSED,
            'disputed'  => PaymentWebhookEvent::STATUS_DISPUTED,
            'failed'    => PaymentWebhookEvent::STATUS_FAILED,
            default     => PaymentWebhookEvent::STATUS_IGNORED,
        };

        $event->update([
            'status'       => $status,
            'payment_id'   => $payment?->id,
            'order_id'     => $order?->id ?? $payment?->order_id,
            'error'        => $applied['error'] ?? null,
            'processed_at' => now(),
        ]);

        return $this->successResponse([
            'status'     => $status,
            'event_uuid' => $event->uuid,
        ], 'ok');
    }

    /**
     * Resolve the driver that verifies callbacks for a gateway code.
     */
    private function verifierFor(string $provider): ?PaymentWebhookVerifier
    {
        $provider = strtolower(trim($provider));

        if ($provider === '') {
            return null;
        }

        $gateway = PaymentGateway::withTrashed()->where('code', $provider)->first();

        if (! $gateway) {
            return null;
        }

        try {
            $driver = $this->paymentService->gatewayFor($gateway->code);
        } catch (Throwable) {
            return null;
        }

        return $driver instanceof PaymentWebhookVerifier ? $driver : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function paymentFromPayload(array $payload): ?Payment
    {
        $reference = trim((string) ($payload['tran_id'] ?? $payload['payment_uuid'] ?? ''));

        if ($reference !== '') {
            $payment = Payment::where('uuid', $reference)->first();

            if ($payment) {
                return $payment;
            }
        }

        $orderUuid = trim((string) ($payload['value_a'] ?? ''));

        if ($orderUuid !== '') {
            return Payment::whereHas('order', fn ($query) => $query->where('uuid', $orderUuid))
                ->latest('id')
                ->first();
        }

        return null;
    }

    /**
     * Strip credentials and signatures before an event payload is stored.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function scrub(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->scrub($value);
                continue;
            }

            if (preg_match('/pass|secret|token|sign/i', (string) $key)) {
                $payload[$key] = is_scalar($value) ? '***' : null;
            }
        }

        return $payload;
    }
}
