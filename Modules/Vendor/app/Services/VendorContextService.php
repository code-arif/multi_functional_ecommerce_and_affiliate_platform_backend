<?php

namespace Modules\Vendor\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Modules\Vendor\Models\VendorStaff;

/**
 * Resolves "which shop is this user working for".
 *
 * Before this existed the vendor surface answered with `$user->vendor` only, so a
 * staff account (`vendor_staff` row, no owned shop) could authenticate and then
 * hit a null vendor on every request. The owner-vendor relation still wins: a
 * user who owns a shop is never treated as staff of another one.
 */
class VendorContextService
{
    public const REQUEST_KEY = 'vendor_context';

    public function forUser(?User $user): ?VendorContext
    {
        if (! $user) {
            return null;
        }

        // Ownership is a database fact, never a loaded relation: the vendor
        // surface points `$user->vendor` at the acting shop for the rest of the
        // request, and trusting that would let staff inherit owner rights (and
        // leak between requests in a long-lived worker).
        $owned = $user->vendor()->first();

        if ($owned) {
            return new VendorContext($owned);
        }

        // A user may staff several shops; the most recent active grant wins until
        // per-shop switching exists.
        $staff = $user->vendorStaff()
            ->with('vendor')
            ->where('is_active', true)
            ->latest('id')
            ->first();

        if (! $staff || ! $staff->vendor) {
            return null;
        }

        return new VendorContext($staff->vendor, $staff);
    }

    /**
     * The context the current request is acting under, as bound by VendorMiddleware.
     */
    public function fromRequest(?Request $request = null): ?VendorContext
    {
        $request ??= request();

        $bound = $request?->attributes->get(self::REQUEST_KEY);

        if ($bound instanceof VendorContext) {
            return $bound;
        }

        return $this->forUser($request?->user());
    }
}
