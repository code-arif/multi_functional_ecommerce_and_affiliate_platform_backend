<?php

namespace Modules\Shipping\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\CourierWebhookEvent;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Services\Courier\CourierDriverManager;
use Throwable;

/**
 * P4.3 — turn a verified courier callback into a shipment status change.
 *
 * Three rules keep this safe:
 *  1. Nothing is applied without a valid HMAC signature from the courier's
 *     configured `webhook_secret`; an unconfigured courier accepts nothing.
 *  2. The event is persisted under `(courier_id, event_id)` before the state
 *     change, so a replay is a no-op.
 *  3. The shipment state machine decides. An event that arrives out of order
 *     (an `in_transit` scan after `delivered`) is recorded as ignored with the
 *     reason instead of corrupting the shipment.
 */
class CourierWebhookService
{
    public function __construct(private readonly ShippingService $shippingService)
    {
    }

    /**
     * Verify `X-Courier-Signature: sha256=<hex hmac of the raw body>`.
     */
    public function verifySignature(Courier $courier, Request $request): bool
    {
        $secret = (string) config("ecommerce.couriers.drivers.{$courier->slug}.webhook_secret", '');

        if ($secret === '') {
            return false;
        }

        $provided = strtolower(trim((string) $request->header('X-Courier-Signature', '')));
        $provided = (string) preg_replace('/^sha256=/', '', $provided);

        if ($provided === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $provided);
    }

    /**
     * Persist the callback once, then apply it through the shipment state machine.
     *
     * @param  array<string, mixed>  $payload
     * @return array{outcome: string, event: CourierWebhookEvent, reason: ?string}
     */
    public function apply(Courier $courier, array $payload): array
    {
        $event = CourierWebhookEvent::firstOrCreate(
            ['courier_id' => $courier->id, 'event_id' => $this->eventId($payload)],
            [
                'event_type'      => isset($payload['event_type']) ? (string) $payload['event_type'] : null,
                'signature_valid' => true,
                'payload'         => $this->scrub($payload),
                'status'          => CourierWebhookEvent::STATUS_RECEIVED,
            ]
        );

        // `received` means an earlier delivery was stored but its processing did
        // not finish, so this delivery retries it. Anything terminal is a replay.
        if (! $event->wasRecentlyCreated && $event->status !== CourierWebhookEvent::STATUS_RECEIVED) {
            Log::info('Duplicate courier webhook ignored', [
                'courier'  => $courier->slug,
                'event_id' => $event->event_id,
                'status'   => $event->status,
            ]);

            return [
                'outcome' => CourierWebhookEvent::STATUS_DUPLICATE,
                'event'   => $event,
                'reason'  => null,
            ];
        }

        $tracking = $this->trackingCode($payload);
        $shipment = $tracking === '' ? null : $this->findShipment($courier, $tracking);

        if (! $shipment) {
            return $this->finish(
                $event,
                CourierWebhookEvent::STATUS_IGNORED,
                null,
                "No shipment matches tracking code \"{$tracking}\"."
            );
        }

        $providerStatus = (string) ($payload['status'] ?? $payload['delivery_status'] ?? '');
        $status = CourierDriverManager::normalizeStatus($providerStatus);

        if ($status === null) {
            return $this->finish(
                $event,
                CourierWebhookEvent::STATUS_IGNORED,
                $shipment->id,
                "Unrecognised courier status \"{$providerStatus}\"."
            );
        }

        if ($shipment->status === $status) {
            return $this->finish(
                $event,
                CourierWebhookEvent::STATUS_IGNORED,
                $shipment->id,
                "Shipment is already \"{$status}\"."
            );
        }

        if (! $shipment->canTransitionTo($status)) {
            return $this->finish(
                $event,
                CourierWebhookEvent::STATUS_IGNORED,
                $shipment->id,
                "Out-of-order courier event: \"{$shipment->status}\" to \"{$status}\" is not a valid transition."
            );
        }

        $description = $this->description($payload, $status);
        $location = isset($payload['location']) ? (string) $payload['location'] : null;

        try {
            $shipment = $this->shippingService->updateStatus($shipment->id, $status, $description, $location);
        } catch (Throwable $e) {
            // A blocked delivery (P4.2 proof of delivery) or a concurrent update
            // must not turn into a 500 the provider retries forever.
            Log::warning('Courier webhook could not advance the shipment', [
                'courier'     => $courier->slug,
                'event_id'    => $event->event_id,
                'shipment_id' => $shipment->id,
                'error'       => $e->getMessage(),
            ]);

            return $this->finish($event, CourierWebhookEvent::STATUS_FAILED, $shipment->id, $e->getMessage());
        }

        return $this->finish($event, CourierWebhookEvent::STATUS_PROCESSED, $shipment->id, null);
    }

    /**
     * @return array{outcome: string, event: CourierWebhookEvent, reason: ?string}
     */
    private function finish(
        CourierWebhookEvent $event,
        string $status,
        ?int $shipmentId,
        ?string $error
    ): array {
        $event->update([
            'status'       => $status,
            'shipment_id'  => $shipmentId,
            'error'        => $error,
            'processed_at' => now(),
        ]);

        return ['outcome' => $status, 'event' => $event->fresh(), 'reason' => $error];
    }

    private function findShipment(Courier $courier, string $tracking): ?Shipment
    {
        return Shipment::query()
            ->where('courier_id', $courier->id)
            ->where(function ($query) use ($tracking) {
                $query->where('carrier_tracking_code', $tracking)
                    ->orWhere('tracking_number', $tracking);
            })
            ->first();
    }

    /** @param array<string, mixed> $payload */
    private function trackingCode(array $payload): string
    {
        foreach (['tracking_code', 'tracking_number', 'consignment_id', 'awb'] as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key])) {
                $value = trim((string) $payload[$key]);

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    /** @param array<string, mixed> $payload */
    private function eventId(array $payload): string
    {
        foreach (['event_id', 'id', 'event_uuid'] as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key]) && trim((string) $payload[$key]) !== '') {
                return substr(trim((string) $payload[$key]), 0, 191);
            }
        }

        // No provider event id: the payload itself is the identity, so an exact
        // replay still deduplicates and a changed payload is a new event.
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '');
    }

    /** @param array<string, mixed> $payload */
    private function description(array $payload, string $status): ?string
    {
        foreach (['message', 'description', 'note', 'remarks'] as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key]) && trim((string) $payload[$key]) !== '') {
                return trim((string) $payload[$key]);
            }
        }

        return null;
    }

    /**
     * Never store credentials or signature material with the event.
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

            if (preg_match('/secret|signature|token|api[_-]?key/i', (string) $key)) {
                $payload[$key] = is_scalar($value) ? '***' : null;
            }
        }

        return $payload;
    }
}
