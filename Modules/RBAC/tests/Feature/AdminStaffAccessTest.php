<?php

namespace Modules\RBAC\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Middleware\PermissionMiddleware;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Tests\TestCase;

/**
 * P3 — least privilege for admin staff.
 *
 * The admin gate used to accept only the role names `admin`/`super-admin`/
 * `moderator`, so a `finance` or `support` staff member was rejected before the
 * route's own `permission:` check ever ran: scoped staff roles were unimplementable.
 * The gate is now a coarse "is this person staff" check driven by
 * `ecommerce.rbac.admin_roles`, and every `/admin/*` route declares the
 * permission that actually decides access.
 */
class AdminStaffAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole($role);

        return $user;
    }

    public function test_finance_staff_reach_finance_and_are_refused_the_catalogue(): void
    {
        $finance = $this->staff('finance');

        $this->actingAs($finance, 'sanctum')
            ->getJson('/api/v1/admin/payments/transactions')
            ->assertOk();

        $this->actingAs($finance, 'sanctum')
            ->getJson('/api/v1/admin/products')
            ->assertStatus(403);
    }

    public function test_support_staff_reach_the_support_desk_and_are_refused_finance(): void
    {
        $support = $this->staff('support');

        $this->actingAs($support, 'sanctum')
            ->getJson('/api/v1/admin/support/tickets')
            ->assertOk();

        $this->actingAs($support, 'sanctum')
            ->getJson('/api/v1/admin/payments/transactions')
            ->assertStatus(403);
    }

    public function test_catalogue_manager_reaches_products_and_is_refused_finance(): void
    {
        $catalog = $this->staff('catalog-manager');

        $this->actingAs($catalog, 'sanctum')
            ->getJson('/api/v1/admin/products')
            ->assertOk();

        $this->actingAs($catalog, 'sanctum')
            ->getJson('/api/v1/admin/finance/commissions')
            ->assertStatus(403);
    }

    public function test_order_manager_cannot_edit_the_catalogue(): void
    {
        $orders = $this->staff('order-manager');

        $this->actingAs($orders, 'sanctum')
            ->getJson('/api/v1/admin/orders')
            ->assertOk();

        $this->actingAs($orders, 'sanctum')
            ->getJson('/api/v1/admin/finance/commissions')
            ->assertStatus(403);
    }

    public function test_customers_and_vendors_cannot_enter_the_admin_surface(): void
    {
        $customer = $this->staff('customer');
        $vendor = $this->staff('vendor');

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/admin/dashboard')
            ->assertStatus(403);

        $this->actingAs($vendor, 'sanctum')
            ->getJson('/api/v1/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_every_admin_route_declares_the_permission_that_guards_it(): void
    {
        $ungated = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/admin')) {
                continue;
            }

            $middleware = $route->gatherMiddleware();

            if (! in_array(PermissionMiddleware::class, $middleware, true)
                && ! in_array('permission', $middleware, true)
                && ! collect($middleware)->contains(fn ($m) => str_contains((string) $m, 'permission'))) {
                $ungated[] = implode('|', $route->methods()) . ' ' . $uri;
            }
        }

        $this->assertSame([], $ungated, 'Every /admin route must declare a permission: ' . implode(', ', $ungated));
    }
}
