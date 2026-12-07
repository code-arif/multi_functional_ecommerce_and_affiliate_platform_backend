<?php

namespace Modules\Shipping\Services\Courier;

use Illuminate\Support\Facades\Http;
use Modules\Shipping\Models\Shipment;

/**
 * Steadfast (Bangladesh) driver — config-gated and off by default.
 *
 * Enable with `STEADFAST_DRIVER_ENABLED=true` plus the API key/secret issued in
 * the merchant portal. Without those keys `isConfigured()` is false and the
 * manager refuses the booking, so an unconfigured install never half-books a
 * parcel. Endpoints follow Steadfast's documented REST API; CI never calls them
 * (tests bind FakeCourierDriver).
 */
class SteadfastCourierDriver implements CourierDriverInterface
{
    public function slug(): string
    {
        return 'steadfast';
    }

    public function isConfigured(): bool
    {
        $cfg = $this->config();

        return (bool) ($cfg['enabled'] ?? false)
            && ! empty($cfg['api_key'])
            && ! empty($cfg['secret_key']);
    }

    public function createShipment(Shipment $shipment): array
    {
        $this->assertConfigured();

        $payload = [
            'invoice'            => (string) ($shipment->order?->order_number ?? $shipment->tracking_number),
            'recipient_name'     => (string) $shipment->recipient_name,
            'recipient_phone'    => (string) $shipment->recipient_phone,
            'recipient_address'  => (string) $shipment->recipient_address,
            'cod_amount'         => $this->codAmount($shipment),
            'note'               => (string) ($shipment->notes ?? ''),
        ];

        try {
            $response = $this->client()->post('/create_order', $payload);
        } catch (\Throwable $e) {
            throw CourierDriverException::fromProvider($this->slug(), $e);
        }

        $body = $response->json() ?: [];

        if (! $response->successful() || (int) ($body['status'] ?? 0) !== 200) {
            $reason = $body['message'] ?? "HTTP {$response->status()}";

            throw new CourierDriverException("Courier [steadfast] rejected the booking: {$reason}");
        }

        $consignment = $body['consignment'] ?? [];

        return [
            'consignment_id' => isset($consignment['consignment_id']) ? (string) $consignment['consignment_id'] : null,
            'tracking_code'  => isset($consignment['tracking_code']) ? (string) $consignment['tracking_code'] : null,
            'label_url'      => null,
            'raw'            => $body,
        ];
    }

    public function cancel(Shipment $shipment): bool
    {
        $this->assertConfigured();

        // Steadfast cancels by consignment id through the merchant portal; the
        // public API has no cancel endpoint, so we never claim a cancellation.
        return false;
    }

    public function track(string $trackingCode): ?string
    {
        $this->assertConfigured();

        try {
            $response = $this->client()->get('/status_by_trackingcode/' . rawurlencode($trackingCode));
        } catch (\Throwable $e) {
            throw CourierDriverException::fromProvider($this->slug(), $e);
        }

        if (! $response->successful()) {
            return null;
        }

        $status = $response->json('delivery_status');

        return is_string($status) && $status !== '' ? strtolower($status) : null;
    }

    public function labelUrl(Shipment $shipment): ?string
    {
        return null;
    }

    private function client()
    {
        $cfg = $this->config();

        return Http::baseUrl(rtrim((string) ($cfg['base_url'] ?? 'https://portal.packzy.com/api/v1'), '/'))
            ->withHeaders([
                'Api-Key'    => (string) $cfg['api_key'],
                'Secret-Key' => (string) $cfg['secret_key'],
                'Accept'     => 'application/json',
            ])
            ->timeout((int) ($cfg['timeout'] ?? 15));
    }

    private function config(): array
    {
        return (array) config('ecommerce.couriers.drivers.steadfast', []);
    }

    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw CourierDriverException::notConfigured($this->slug());
        }
    }

    /** COD is collected by the courier only while the order is still unpaid. */
    private function codAmount(Shipment $shipment): float
    {
        $order = $shipment->order;

        if (! $order || $order->payment_method !== 'cod' || $order->payment_status === 'paid') {
            return 0.0;
        }

        return (float) $order->total_amount;
    }
}
