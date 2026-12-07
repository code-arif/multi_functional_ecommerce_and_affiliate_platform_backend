<?php

namespace Modules\Shipping\Services\Courier;

use Modules\Shipping\Models\Shipment;

/**
 * P4.3 — one seam for every courier API.
 *
 * Drivers stay thin: they talk to the provider and return plain arrays, so the
 * shipping services own state changes and tests can use FakeCourierDriver with
 * no network at all.
 */
interface CourierDriverInterface
{
    /** Courier slug this driver serves (matches `couriers.slug`). */
    public function slug(): string;

    /** Whether credentials/config are present. A driver that is not configured refuses work. */
    public function isConfigured(): bool;

    /**
     * Book the parcel with the provider.
     *
     * @return array{consignment_id: ?string, tracking_code: ?string, label_url: ?string, raw: array}
     *
     * @throws CourierDriverException when the provider rejects the booking
     */
    public function createShipment(Shipment $shipment): array;

    /** Cancel a booking. Returns false when the provider cannot cancel it any more. */
    public function cancel(Shipment $shipment): bool;

    /** Current provider status slug, or null when the provider has no record of it. */
    public function track(string $trackingCode): ?string;

    /** Printable label URL, when the provider exposes one. */
    public function labelUrl(Shipment $shipment): ?string;
}
