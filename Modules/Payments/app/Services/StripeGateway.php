<?php

namespace Modules\Payments\Services;

use Stripe\Stripe;
use Stripe\Charge;
use Stripe\Refund;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Modules\Payments\Models\PaymentGateway;
use Throwable;

/**
 * Stripe driver.
 *
 * Two rules keep this safe:
 *  - A charge is only attempted with a payment method supplied by the customer,
 *    and it carries an idempotency key so a retried request cannot double-charge.
 *  - A callback only changes money state when its `Stripe-Signature` verifies
 *    against the endpoint secret; nothing in the payload is trusted before that.
 */
class StripeGateway implements PaymentGatewayInterface, ConfigurableGatewayInterface, PaymentWebhookVerifier
{
    private ?PaymentGateway $gateway = null;

    /** Signed payloads older than this are rejected (replay window). */
    private const SIGNATURE_TOLERANCE_SECONDS = 300;

    public function __construct()
    {
        Stripe::setApiKey(config('services.stripe.secret'));
    }

    public function configure(PaymentGateway $gateway): void
    {
        $this->gateway = $gateway;

        // Admin-configured credentials win over the deployment .env fallback, so a
        // gateway can be rotated without a redeploy.
        $secret = $this->credential('secret_key');
        if ($secret) {
            Stripe::setApiKey($secret);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function charge(array $data): array
    {
        $source = $data['source'] ?? $data['token'] ?? $data['payment_method'] ?? null;

        if (! $source) {
            return [
                'success' => false,
                'status'  => 'failed',
                'message' => 'A card or payment method is required to charge with Stripe.',
            ];
        }

        try {
            $charge = Charge::create([
                'amount'   => (int) round(((float) ($data['amount'] ?? 0)) * 100),
                'currency' => strtolower((string) ($data['currency'] ?? 'usd')),
                'source'   => $source,
                'description' => 'Order #' . ($data['order_number'] ?? $data['order_id'] ?? ''),
                'metadata' => array_filter([
                    'order_id'     => $data['order_id'] ?? null,
                    'order_uuid'   => $data['order_uuid'] ?? null,
                    'payment_uuid' => $data['payment_uuid'] ?? null,
                ]),
            ], [
                // A retried request for the same attempt returns the first charge
                // instead of taking the money twice.
                'idempotency_key' => 'charge:' . ($data['payment_uuid'] ?? $data['order_id'] ?? $source),
            ]);

            return [
                'success'        => true,
                'transaction_id' => $charge->id,
                'status'         => $charge->status === 'succeeded' ? 'completed' : 'pending',
                'charge'         => $charge->toArray(),
                'message'        => 'Payment processed successfully.',
            ];
        } catch (Throwable $e) {
            Log::channel('payments')->error('Stripe payment failed', [
                'error'    => $e->getMessage(),
                'order_id' => $data['order_id'] ?? null,
            ]);

            return [
                'success' => false,
                'status'  => 'failed',
                'message' => 'The card payment could not be completed.',
            ];
        }
    }

    public function refund(string $transactionId, float $amount): array
    {
        try {
            $refund = Refund::create([
                'charge' => $transactionId,
                'amount' => (int) round($amount * 100),
            ]);

            return [
                'success'   => true,
                'refund_id' => $refund->id,
                'status'    => $refund->status,
                'message'   => 'Refund processed successfully.',
            ];
        } catch (Throwable $e) {
            Log::channel('payments')->error('Stripe refund failed', [
                'transaction_id' => $transactionId,
                'error'          => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'status'  => 'failed',
                'message' => 'The refund was rejected by Stripe.',
            ];
        }
    }

    public function verify(string $transactionId): array
    {
        try {
            $charge = Charge::retrieve($transactionId);

            return [
                'success'        => true,
                'status'         => $charge->status === 'succeeded' ? 'completed' : $charge->status,
                'transaction_id' => $charge->id,
                'amount'         => $charge->amount / 100,
                'currency'       => $charge->currency,
                'charge'         => $charge->toArray(),
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'status'  => 'unknown',
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Verify a Stripe webhook.
     *
     * Stripe signs `"{timestamp}.{raw body}"` with the endpoint secret and sends
     * `Stripe-Signature: t=<ts>,v1=<hmac>`. Only a signature computed over the
     * exact bytes we received is accepted, and only inside the replay window.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $headers
     */
    public function verifyWebhook(array $payload, string $rawBody, array $headers = []): WebhookResult
    {
        $secret = $this->credential('webhook_secret');

        if (! $secret) {
            return new WebhookResult(
                valid: false,
                eventId: '',
                eventType: null,
                outcome: 'invalid',
                message: 'Stripe webhook secret is not configured.',
            );
        }

        $header = $this->header($headers, 'stripe-signature');

        if ($header === '') {
            return new WebhookResult(
                valid: false,
                eventId: '',
                eventType: null,
                outcome: 'invalid',
                message: 'Missing Stripe-Signature header.',
            );
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);

            if ($key === 't') {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value) {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            return new WebhookResult(
                valid: false,
                eventId: '',
                eventType: null,
                outcome: 'invalid',
                message: 'Malformed Stripe-Signature header.',
            );
        }

        if (abs(time() - $timestamp) > self::SIGNATURE_TOLERANCE_SECONDS) {
            return new WebhookResult(
                valid: false,
                eventId: '',
                eventType: null,
                outcome: 'invalid',
                message: 'Stripe signature timestamp is outside the allowed window.',
            );
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);

        $matched = false;
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                $matched = true;
                break;
            }
        }

        if (! $matched) {
            return new WebhookResult(
                valid: false,
                eventId: '',
                eventType: null,
                outcome: 'invalid',
                message: 'Invalid Stripe webhook signature.',
            );
        }

        $event = json_decode($rawBody, true);

        if (! is_array($event) || empty($event['id'])) {
            return new WebhookResult(
                valid: false,
                eventId: '',
                eventType: null,
                outcome: 'invalid',
                message: 'Stripe webhook body is not a valid event.',
            );
        }

        $type = (string) ($event['type'] ?? '');
        $object = Arr::get($event, 'data.object', []);
        $amount = isset($object['amount_received'])
            ? ((float) $object['amount_received']) / 100
            : (isset($object['amount']) ? ((float) $object['amount']) / 100 : null);

        $outcome = match ($type) {
            'payment_intent.succeeded', 'charge.succeeded' => 'paid',
            'payment_intent.payment_failed', 'charge.failed' => 'failed',
            'payment_intent.canceled' => 'cancelled',
            default => 'ignored',
        };

        return new WebhookResult(
            valid: true,
            eventId: (string) $event['id'],
            eventType: $type,
            outcome: $outcome,
            transactionId: $object['id'] ?? null,
            reference: Arr::get($object, 'metadata.payment_uuid'),
            amount: $amount,
            currency: isset($object['currency']) ? strtoupper((string) $object['currency']) : null,
            message: $outcome === 'ignored' ? "No payment state change for {$type}." : null,
            raw: $event,
        );
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
            }
        }

        return '';
    }

    private function credential(string $key): ?string
    {
        $value = $this->gateway?->credentials[$key] ?? null;

        if ($value === null || $value === '') {
            $value = config("services.stripe.{$key}");
        }

        return ($value === null || $value === '') ? null : (string) $value;
    }
}
