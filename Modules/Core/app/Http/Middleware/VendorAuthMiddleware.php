<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Vendor\Services\VendorContextService;

class VendorAuthMiddleware
{
    use ApiResponse;

    public function __construct(private VendorContextService $contexts)
    {
    }

    /**
     * Allow any authenticated user who works for a vendor shop (owner or active
     * staff, regardless of the shop's approved/pending/suspended/rejected status)
     * so they can inspect status, upload KYC documents and open support tickets.
     */
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (! $user) {
            return $this->unauthorizedResponse('Authentication required.');
        }

        $context = $this->contexts->forUser($user);

        if (! $context) {
            return $this->forbiddenResponse('You are not registered as a vendor.');
        }

        $request->attributes->set(VendorContextService::REQUEST_KEY, $context);

        if (! $user->relationLoaded('vendor') || $user->getRelation('vendor')?->id !== $context->vendor->id) {
            $user->setRelation('vendor', $context->vendor);
        }

        return $next($request);
    }
}
