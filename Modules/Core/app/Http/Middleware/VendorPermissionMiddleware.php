<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\Core\Traits\ApiResponse;
use Modules\Vendor\Services\VendorContextService;

/**
 * Shop-scoped permission gate.
 *
 * An owner passes everything on their own shop. A staff member passes only the
 * permissions granted on their `vendor_staff` row, so one invitee can run orders
 * without touching payouts, and the grant is per shop rather than a global role.
 *
 * Runs after `vendor`, which binds the context to the request.
 */
class VendorPermissionMiddleware
{
    use ApiResponse;

    public function __construct(private VendorContextService $contexts)
    {
    }

    public function handle(Request $request, Closure $next, string ...$permissions)
    {
        $context = $this->contexts->fromRequest($request);

        if (! $context) {
            return $this->forbiddenResponse('You are not registered as a vendor.');
        }

        foreach ($permissions as $permission) {
            if ($context->can($permission)) {
                return $next($request);
            }
        }

        Log::channel('security')->warning('Unauthorized vendor staff access', [
            'user_id'     => $request->user()?->id,
            'vendor_id'   => $context->vendor->id,
            'staff_id'    => $context->staff?->id,
            'permissions' => $permissions,
            'url'         => $request->fullUrl(),
        ]);

        return $this->forbiddenResponse(
            'You do not have permission to perform this action for this shop.'
        );
    }
}
