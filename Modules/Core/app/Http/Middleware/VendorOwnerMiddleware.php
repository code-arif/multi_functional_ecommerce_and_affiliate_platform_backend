<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Vendor\Services\VendorContextService;

/**
 * Shop administration (staff, payout accounts, shop settings) stays with the owner.
 *
 * Staff can be granted operational permissions, but not the right to add more
 * staff or redirect the shop's money. Anything a staff member may not do is
 * refused here with a clear message instead of failing on a missing relation.
 */
class VendorOwnerMiddleware
{
    use ApiResponse;

    public function __construct(private VendorContextService $contexts)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $context = $this->contexts->fromRequest($request);

        if (! $context) {
            return $this->forbiddenResponse('You are not registered as a vendor.');
        }

        if ($context->isStaff()) {
            return $this->forbiddenResponse('Only the shop owner can do this.');
        }

        return $next($request);
    }
}
