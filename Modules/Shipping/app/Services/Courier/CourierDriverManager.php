<?php

namespace Modules\Shipping\Services\Courier;

use Modules\Shipping\Models\Courier;

/**
 * P4.3 — resolves the driver for a courier row.
 *
 * A courier in the database with no configured driver is a normal state: it
 * works through manual status updates. Booking through the API then fails with a
 * clear 422 instead of doing nothing.
 */
class CourierDriverManager
{
    public function driverFor(Courier $courier): CourierDriverInterface
    {
        $slug = (string) $courier->slug;
        $cfg = config("ecommerce.couriers.drivers.{$slug}");

        if (! is_array($cfg) || empty($cfg['class']) || ! class_exists($cfg['class'])) {
            return new NullCourierDriver($slug);
        }

        /** @var CourierDriverInterface $driver */
        $driver = app($cfg['class']);

        return $driver;
    }

    /** Booking is only possible when the courier has a real, configured driver. */
    public function supportsBooking(Courier $courier): bool
    {
        $driver = $this->driverFor($courier);

        return ! $driver instanceof NullCourierDriver && $driver->isConfigured();
    }

    /**
     * Map a provider status slug onto our shipment status. Providers disagree on
     * wording, so the aliases live here rather than in each driver.
     */
    public static function normalizeStatus(?string $providerStatus): ?string
    {
        if ($providerStatus === null) {
            return null;
        }

        $key = strtolower(trim($providerStatus));

        return match ($key) {
            'pending', 'in_review', 'hold', 'on_hold'      => 'pending',
            'processing', 'approved'                        => 'processing',
            'picked_up', 'picked', 'received'               => 'picked_up',
            'in_transit', 'transit', 'dispatched', 'shipped' => 'in_transit',
            'out_for_delivery', 'out-for-delivery'          => 'out_for_delivery',
            'delivered', 'completed', 'success'             => 'delivered',
            'failed', 'failed_delivery', 'cancelled_by_customer' => 'failed',
            'returned', 'return', 'returned_to_merchant'    => 'returned',
            'cancelled', 'canceled'                         => 'cancelled',
            default                                         => null,
        };
    }
}
