<?php

namespace Modules\Shipping\Services\Courier;

use Modules\Shipping\Models\Shipment;

/**
 * The default when a courier has no API driver: everything still works through
 * manual status updates, but booking through the API is refused with a clear
 * message instead of pretending to succeed.
 */
class NullCourierDriver implements CourierDriverInterface
{
    public function __construct(private string $slug = 'manual') {}

    public function slug(): string
    {
        return $this->slug;
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function createShipment(Shipment $shipment): array
    {
        throw CourierDriverException::noDriver($this->slug);
    }

    public function cancel(Shipment $shipment): bool
    {
        return false;
    }

    public function track(string $trackingCode): ?string
    {
        return null;
    }

    public function labelUrl(Shipment $shipment): ?string
    {
        return null;
    }
}
