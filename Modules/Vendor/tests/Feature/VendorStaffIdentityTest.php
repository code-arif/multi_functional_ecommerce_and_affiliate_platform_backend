<?php

namespace Modules\Vendor\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Orders\Models\Order;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorStaff;
use Tests\TestCase;

/**
 * P3 — vendor staff identity.
 *
 * `VendorStaff` existed but nothing read it and `VendorMiddleware` required
 * `$user->vendor`, so a staff account could authenticate and then hit a null shop
 * on every request. Staff now resolve to the shop they work for, are scoped to it,
 * and see only the modules their own grant covers.
 */
class VendorStaffIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);
    }

    private function shop(string $name = 'Shop'): array
    {
        $owner = User::create([
            'name'     => $name . ' Owner',
            'email'    => strtolower($name) . '-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $owner->assignRole('vendor');

        $vendor = Vendor::create([
            'user_id'         => $owner->id,
            'shop_name'       => $name . ' Ltd',
            'slug'            => strtolower($name) . '-' . uniqid(),
            'status'          => 'active',
            'commission_rate' => 10,
        ]);

        return [$owner, $vendor];
    }

    private function staff(Vendor $vendor, array $permissions = ['orders.view'], bool $active = true): User
    {
        $user = User::create([
            'name'     => 'Staffer ' . uniqid(),
            'email'    => 'staff-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('secret-pass'),
            'status'   => 'active',
        ]);
        $user->assignRole('vendor');

        VendorStaff::create([
            'vendor_id'   => $vendor->id,
            'user_id'     => $user->id,
            'role'        => 'staff',
            'permissions' => $permissions,
            'is_active'   => $active,
        ]);

        return $user;
    }

    public function test_staff_log_in_with_their_own_credentials_and_receive_the_shop_and_grants(): void
    {
        [, $vendor] = $this->shop('Alpha');
        $staff = $this->staff($vendor, ['orders.view', 'orders.manage']);

        $response = $this->postJson('/api/v1/auth/vendor/login', [
            'email'    => $staff->email,
            'password' => 'secret-pass',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.shop.uuid', $vendor->uuid)
            ->assertJsonPath('data.is_owner', false)
            ->assertJsonPath('data.permissions', ['orders.view', 'orders.manage']);

        $this->assertNotEmpty($response->json('data.token'));
    }

    public function test_staff_see_only_their_own_shops_orders(): void
    {
        [, $mine] = $this->shop('Mine');
        [, $theirs] = $this->shop('Theirs');
        $staff = $this->staff($mine, ['orders.view']);

        Order::factory()->create(['vendor_id' => $mine->id]);
        Order::factory()->create(['vendor_id' => $theirs->id]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.vendor_id', $mine->id);
    }

    public function test_staff_cannot_read_another_shops_order(): void
    {
        [, $mine] = $this->shop('Mine');
        [, $theirs] = $this->shop('Theirs');
        $staff = $this->staff($mine, ['orders.view', 'orders.manage']);

        $foreignOrder = Order::factory()->create(['vendor_id' => $theirs->id]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/orders/' . $foreignOrder->uuid)
            ->assertStatus(404);
    }

    public function test_staff_without_the_orders_grant_are_refused_orders_but_keep_their_own_module(): void
    {
        [, $vendor] = $this->shop('Scoped');
        $staff = $this->staff($vendor, ['products.view']);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/orders')
            ->assertStatus(403);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/products')
            ->assertOk();
    }

    public function test_view_only_staff_cannot_change_an_order(): void
    {
        [, $vendor] = $this->shop('Viewer');
        $staff = $this->staff($vendor, ['orders.view']);

        $order = Order::factory()->create(['vendor_id' => $vendor->id, 'status' => 'confirmed']);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/orders/' . $order->uuid)
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->patchJson('/api/v1/vendor/orders/' . $order->uuid . '/status', ['status' => 'processing'])
            ->assertStatus(403);

        $this->assertSame('confirmed', $order->fresh()->status->value ?? $order->fresh()->status);
    }

    public function test_staff_cannot_manage_the_shop_administration(): void
    {
        [, $vendor] = $this->shop('Admin');
        $staff = $this->staff($vendor, ['orders.view', 'orders.manage', 'products.view']);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/staff')
            ->assertStatus(403);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/bank-accounts')
            ->assertStatus(403);
    }

    public function test_inactive_staff_are_refused_everywhere(): void
    {
        [, $vendor] = $this->shop('Inactive');
        $staff = $this->staff($vendor, ['orders.view'], active: false);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/orders')
            ->assertStatus(403)
            ->assertJsonPath('code', 'VENDOR_STAFF_INACTIVE');

        $this->postJson('/api/v1/auth/vendor/login', [
            'email'    => $staff->email,
            'password' => 'secret-pass',
        ])->assertStatus(403);
    }

    public function test_staff_without_an_operational_grant_cannot_reach_the_dashboard(): void
    {
        [, $vendor] = $this->shop('Dash');
        $staff = $this->staff($vendor, ['products.view']);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/dashboard')
            ->assertOk();

        $blind = $this->staff($vendor, []);

        $this->actingAs($blind, 'sanctum')
            ->getJson('/api/v1/vendor/dashboard')
            ->assertStatus(403);

        $this->actingAs($blind, 'sanctum')
            ->getJson('/api/v1/vendor/followers')
            ->assertStatus(403);
    }

    public function test_an_unscoped_vendor_route_is_denied_to_staff_by_default(): void
    {
        [$owner, $vendor] = $this->shop('Unscoped');
        $staff = $this->staff($vendor, ['orders.view', 'orders.manage', 'products.view']);

        // Simulates a vendor route added without a scope: it must stay closed to
        // staff until someone decides which grant it needs.
        \Illuminate\Support\Facades\Route::middleware(['auth:sanctum', 'vendor'])
            ->get('api/v1/vendor/__unscoped-probe', fn () => response()->json(['success' => true]));

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/__unscoped-probe')
            ->assertStatus(403);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/vendor/__unscoped-probe')
            ->assertOk();
    }

    public function test_every_vendor_route_declares_which_grant_it_needs(): void
    {
        $unscoped = [];

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/vendor/')) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            $isVendorSurface = collect($middleware)->contains(
                fn ($m) => is_string($m) && str_contains($m, 'VendorMiddleware')
            ) || collect($middleware)->contains(
                fn ($m) => is_string($m) && str_contains($m, 'VendorAuthMiddleware')
            );

            if (! $isVendorSurface) {
                continue;
            }

            $scoped = collect($middleware)->contains(fn ($m) => is_string($m) && (
                $m === 'vendor.owner' || str_starts_with($m, 'vendor.permission')
            ));

            if (! $scoped) {
                $unscoped[] = implode('|', $route->methods()) . ' ' . $uri;
            }
        }

        $this->assertSame([], $unscoped, 'Every vendor route must declare a grant: ' . implode(', ', $unscoped));
    }

    public function test_the_owner_keeps_full_access_to_their_shop(): void
    {
        [$owner, $vendor] = $this->shop('Owner');

        Order::factory()->create(['vendor_id' => $vendor->id]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/vendor/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/vendor/staff')
            ->assertOk();
    }
}
