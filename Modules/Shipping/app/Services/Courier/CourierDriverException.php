<?php

namespace Modules\Shipping\Services\Courier;

use RuntimeException;
use Throwable;

/**
 * A courier call failed (no credentials, provider rejection, transport error).
 * Controllers translate this into a 422 with the driver's message.
 */
class CourierDriverException extends RuntimeException
{
    public static function notConfigured(string $slug): self
    {
        return new self("Courier driver [{$slug}] is not configured. Add its credentials before booking.");
    }

    public static function noDriver(string $slug): self
    {
        return new self("Courier [{$slug}] has no automated driver. Update the shipment status manually.");
    }

    public static function fromProvider(string $slug, Throwable $e): self
    {
        return new self("Courier [{$slug}] call failed: {$e->getMessage()}", 0, $e);
    }
}
