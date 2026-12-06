<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\Core\Traits\ApiResponse;
use Modules\Vendor\Services\VendorContextService;

/**
 * Coarse vendor-surface gate: resolve *which shop* this request acts for.
 *
 * Both a shop owner and an active staff member resolve to a vendor, so staff can
 * finally authenticate and work. The resolved vendor is bound to the request and
 * loaded onto the user's `vendor` relation for the rest of the request, which
 * keeps the existing shop-scoped controllers correct without letting them see any
 * other vendor's data.
 *
 * What staff may *do* is decided per route by `vendor.permission:` (and
 * `vendor.owner` for the shop's own administration).
 */
class VendorMiddleware
{
    use ApiResponse;

    public function __construct(private VendorContextService $contexts)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (! $user) {
            return $this->unauthorizedResponse('Authentication required.');
        }

        $context = $this->contexts->forUser($user);

        if (! $context) {
            $staff = $user->vendorStaff()->latest('id')->first();

            if ($staff && ! $staff->is_active) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your staff access to this shop has been deactivated.',
                    'code'    => 'VENDOR_STAFF_INACTIVE',
                    'data'    => ['staff_uuid' => $staff->uuid],
                ], 403);
            }

            return $this->forbiddenResponse('You are not registered as a vendor.');
        }

        $vendor = $context->vendor;

        if ($vendor->status !== 'active') {
            $message = match ($vendor->status) {
                'pending'   => 'Your shop is currently pending verification or review.',
                'suspended' => 'Your shop has been suspended.',
                'rejected'  => 'Your vendor application was rejected.',
                default     => 'Your vendor account is not active.',
            };

            return response()->json([
                'success' => false,
                'message' => $message,
                'code'    => 'VENDOR_NOT_ACTIVE',
                'data'    => [
                    'status'           => $vendor->status,
                    'rejection_reason' => $vendor->rejection_reason,
                ],
            ], 403);
        }

        // Default-deny for staff: a vendor route that does not say which grant it
        // needs belongs to the shop owner. Without this, every new vendor route
        // would be silently open to every staff account the moment it is added.
        if ($context->isStaff() && ! $this->routeDeclaresVendorScope($request)) {
            Log::channel('security')->warning('Unscoped vendor route blocked for staff', [
                'user_id' => $user->id,
                'vendor_id' => $vendor->id,
                'route' => $request->route()?->uri(),
            ]);

            return $this->forbiddenResponse('This section is restricted to the shop owner.');
        }

        $request->attributes->set(VendorContextService::REQUEST_KEY, $context);

        // Shop-scoped controllers read `$user->vendor`; for staff that relation is
        // empty, so point it at the shop they work for (never another one).
        // Ownership is still decided from the database in VendorContextService, so
        // this shortcut can never grant staff owner rights.
        if (! $user->relationLoaded('vendor') || $user->getRelation('vendor')?->id !== $vendor->id) {
            $user->setRelation('vendor', $vendor);
        }

        return $next($request);
    }

    /**
     * A route is scoped for staff when it declares `vendor.permission:` or
     * `vendor.owner`. Group middleware counts, so a whole module can be scoped once.
     */
    private function routeDeclaresVendorScope(Request $request): bool
    {
        $route = $request->route();

        if (! $route) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            if ($middleware === 'vendor.owner' || str_starts_with($middleware, 'vendor.permission')) {
                return true;
            }
        }

        return false;
    }
}
