<?php

namespace Modules\Core\Http\Middleware;

use Modules\Core\Traits\ApiResponse;
use Closure;
use Illuminate\Http\Request;

class AdminMiddleware
{
    use ApiResponse;

    /**
     * Coarse staff gate for the admin surface.
     *
     * It answers "is this person allowed in the admin panel at all", not "may
     * they do this thing": every `/admin/*` route declares its own
     * `permission:` middleware, which is what actually decides access. The role
     * list is configuration (`ecommerce.rbac.admin_roles`) so a new staff role
     * (finance, support, catalog manager…) does not need a code change to log in.
     */
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (! $user) {
            return $this->forbiddenResponse('Admin access required.');
        }

        if ($user->isAdmin() || $user->isModerator()) {
            return $next($request);
        }

        $staffRoles = (array) config('ecommerce.rbac.admin_roles', []);

        if ($staffRoles !== [] && method_exists($user, 'hasAnyRole') && $user->hasAnyRole($staffRoles)) {
            return $next($request);
        }

        return $this->forbiddenResponse('Admin access required.');
    }
}
