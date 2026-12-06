<?php

namespace Modules\Vendor\Services;

use Illuminate\Support\Facades\Route;

/**
 * The grants a shop owner may give a staff member.
 *
 * The list is read from the vendor routes themselves: whatever a route gates with
 * `vendor.permission:<name>` is a valid grant, and nothing else is. A typo in a
 * staff permission therefore cannot silently grant nothing, and a new gated module
 * becomes assignable the moment its route declares the permission — no second list
 * to keep in sync.
 */
class VendorPermissionCatalog
{
    /**
     * @return array<int, string>
     */
    public function staff(): array
    {
        $permissions = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'vendor.permission')) {
                    continue;
                }

                $parameters = explode(':', $middleware, 2)[1] ?? '';

                foreach (explode(',', $parameters) as $permission) {
                    $permission = trim($permission);

                    if ($permission !== '') {
                        $permissions[$permission] = true;
                    }
                }
            }
        }

        $names = array_keys($permissions);
        sort($names);

        return $names;
    }

    /**
     * @param  array<int, mixed>  $permissions
     * @return array<int, string> the names that are not valid grants
     */
    public function unknown(array $permissions): array
    {
        $valid = $this->staff();

        return array_values(array_filter(
            array_map(fn ($p) => is_string($p) ? trim($p) : (string) $p, $permissions),
            fn (string $permission) => ! in_array($permission, $valid, true),
        ));
    }
}
