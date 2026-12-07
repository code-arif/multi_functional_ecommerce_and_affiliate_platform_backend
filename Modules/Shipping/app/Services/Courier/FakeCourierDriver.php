<?php

namespace Modules\Shipping\Services\Courier;

use Modules\Shipping\Models\Shipment;

/**
 * Deterministic stand-in for a courier API. Tests (and local demos) bind this
 * driver so nothing depends on a sandbox being reachable.
 */
class FakeCourierDriver implements CourierDriverInterface
{
    /** @var array<int, array{action: string, shipment_id: int}> */
    public static array $calls = [];

    public static ?string $lastTrackingCode = null;

    public function slug(): string
    {
        return 'fake';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createShipment(Shipment $shipment): array
    {
        $trackingCode = 'FAKE-' . $shipment->tracking_number;
        self::$calls[] = ['action' => 'create', 'shipment_id' => $shipment->id];
        self::$lastTrackingCode = $trackingCode;

        return [
            'consignment_id' => (string) $shipment->id,
            'tracking_code'  => $trackingCode,
            'label_url'      => "https://courier.test/labels/{$trackingCode}.pdf",
            'raw'            => ['driver' => 'fake'],
        ];
    }

    public function cancel(Shipment $shipment): bool
    {
        self::$calls[] = ['action' => 'cancel', 'shipment_id' => $shipment->id];

        return true;
    }

    public function track(string $trackingCode): ?string
    {
        self::$calls[] = ['action' => 'track', 'shipment_id' => 0];

        return 'in_transit';
    }

    public function labelUrl(Shipment $shipment): ?string
    {
        return "https://courier.test/labels/{$shipment->carrier_tracking_code}.pdf";
    }
}
