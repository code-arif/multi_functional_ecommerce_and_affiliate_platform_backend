<?php

namespace Modules\Cart\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Modules\Cart\Models\Wishlist;
use Modules\Notifications\Emails\CustomerAlertMail;
use Modules\Notifications\Models\NotificationLog;
use Modules\Notifications\Notifications\CustomerAlertNotification;
use Modules\Notifications\Notifications\ProductWishlistedAdminNotification;
use Modules\Notifications\Notifications\ProductWishlistedVendorNotification;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WishlistAdminAndNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        foreach ([
            'products.view',
            'products.delete',
            'notifications.view',
            'notifications.send',
            'notifications.manage',
        ] as $permissionName) {
            $permission = Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
            $this->adminRole->givePermissionTo($permission);
        }
    }

    public function test_vendor_product_wishlisted_notifies_both_vendor_and_admin(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');

        $vendorUser = User::factory()->create(['status' => 'active']);
        $vendorUser->assignRole('vendor');
        $vendor = Vendor::factory()->create([
            'user_id'   => $vendorUser->id,
            'shop_name' => 'TechZone Store',
            'status'    => 'approved',
        ]);

        $customer = User::factory()->create(['status' => 'active', 'name' => 'Alice Shopper']);
        $customer->assignRole('customer');

        $product = Product::factory()->create([
            'vendor_id' => $vendor->id,
            'name'      => 'Mechanical Keyboard Pro',
            'status'    => 'active',
        ]);

        // Add to wishlist -> notifies vendor AND admin
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist', ['product_uuid' => $product->uuid])
            ->assertOk()
            ->assertJsonPath('data.wishlisted', true);

        Notification::assertSentTo($admin, ProductWishlistedAdminNotification::class);
        Notification::assertSentTo($vendorUser, ProductWishlistedVendorNotification::class);

        $this->assertDatabaseHas('notification_logs', [
            'context'         => 'wishlist_admin_alert',
            'recipient_group' => 'admins',
            'product_id'      => $product->id,
        ]);
        $this->assertDatabaseHas('notification_logs', [
            'context'         => 'wishlist_vendor_alert',
            'recipient_group' => 'vendor',
            'recipient_id'    => $vendorUser->id,
            'product_id'      => $product->id,
        ]);

        // Removing from wishlist must NOT trigger new notifications
        Notification::fake();
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist', ['product_uuid' => $product->uuid])
            ->assertOk()
            ->assertJsonPath('data.wishlisted', false);

        Notification::assertNothingSent();
    }

    public function test_platform_owned_product_wishlisted_notifies_only_admin(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');

        $unrelatedVendorUser = User::factory()->create(['status' => 'active']);
        $unrelatedVendorUser->assignRole('vendor');
        Vendor::factory()->create([
            'user_id' => $unrelatedVendorUser->id,
            'status'  => 'approved',
        ]);

        $customer = User::factory()->create(['status' => 'active']);
        $customer->assignRole('customer');

        $platformProduct = Product::factory()->create([
            'vendor_id' => null,
            'name'      => 'Zenvex Official Backpack',
            'status'    => 'active',
        ]);

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/wishlist', ['product_uuid' => $platformProduct->uuid])
            ->assertOk()
            ->assertJsonPath('data.wishlisted', true);

        Notification::assertSentTo($admin, ProductWishlistedAdminNotification::class);
        Notification::assertNotSentTo($unrelatedVendorUser, ProductWishlistedVendorNotification::class);
        Notification::assertCount(1);
    }

    public function test_admin_wishlist_monitor_shows_user_product_vendor_and_supports_filters(): void
    {
        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');

        $vendorUser = User::factory()->create(['status' => 'active']);
        $vendorUser->assignRole('vendor');
        $vendor = Vendor::factory()->create([
            'user_id'   => $vendorUser->id,
            'shop_name' => 'AudioCraftBD',
            'status'    => 'approved',
        ]);

        $customer = User::factory()->create([
            'name'   => 'Karim Buyer',
            'email'  => 'karim@example.com',
            'status' => 'active',
        ]);
        $customer->assignRole('customer');

        $vendorProduct = Product::factory()->create([
            'vendor_id'      => $vendor->id,
            'name'           => 'Studio Monitor M50',
            'stock_quantity' => 12,
            'total_stock'    => 12,
            'wishlist_count' => 1,
            'status'         => 'active',
        ]);

        $platformProduct = Product::factory()->create([
            'vendor_id'      => null,
            'name'           => 'Official USB-C Hub',
            'stock_quantity' => 0,
            'total_stock'    => 0,
            'wishlist_count' => 1,
            'status'         => 'active',
        ]);

        Wishlist::create(['user_id' => $customer->id, 'product_id' => $vendorProduct->id]);
        Wishlist::create(['user_id' => $customer->id, 'product_id' => $platformProduct->id]);

        // Non-admin blocked
        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/admin/wishlists')
            ->assertForbidden();

        // Full monitor response
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/wishlists')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('summary.total_wishlists', 2)
            ->assertJsonPath('summary.vendor_product_wishlists', 1)
            ->assertJsonPath('summary.platform_product_wishlists', 1);

        // Filter by owner_type=vendor
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/wishlists?owner_type=vendor')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.name', 'Karim Buyer')
            ->assertJsonPath('data.0.product.name', 'Studio Monitor M50')
            ->assertJsonPath('data.0.product.owner_type', 'vendor')
            ->assertJsonPath('data.0.vendor.shop_name', 'AudioCraftBD');

        // Filter by owner_type=platform
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/wishlists?owner_type=platform')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.name', 'Official USB-C Hub')
            ->assertJsonPath('data.0.product.owner_type', 'platform')
            ->assertJsonPath('data.0.vendor', null);
    }

    public function test_admin_can_send_both_app_and_email_notifications_and_manage_dispatch_logs(): void
    {
        Notification::fake();
        Mail::fake();

        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');

        $customer = User::factory()->create([
            'name'   => 'Nadia Customer',
            'email'  => 'nadia@example.com',
            'status' => 'active',
        ]);
        $customer->assignRole('customer');

        $product = Product::factory()->create([
            'name'   => 'Smart Espresso Maker',
            'status' => 'active',
        ]);

        $wishlist = Wishlist::create([
            'user_id'    => $customer->id,
            'product_id' => $product->id,
        ]);

        // 1. Send via BOTH (in-app + email) from Wishlist Monitor
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/wishlists/{$wishlist->uuid}/notify", [
                'channel' => 'both',
                'title'   => 'Price Drop on Your Wishlisted Item',
                'message' => 'Good news! Smart Espresso Maker now has a special offer available.',
                'type'    => 'wishlist',
            ])
            ->assertCreated()
            ->assertJsonPath('data.channel', 'both')
            ->assertJsonPath('data.in_app_sent', true)
            ->assertJsonPath('data.email_sent', true)
            ->assertJsonPath('data.status', 'dispatched');

        Notification::assertSentTo($customer, CustomerAlertNotification::class);
        Mail::assertQueued(CustomerAlertMail::class, function (CustomerAlertMail $mail) use ($customer) {
            return $mail->hasTo($customer->email);
        });

        // 2. Send standalone email-only alert via separated Admin Notification Manager endpoint
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/notifications/send', [
                'user_uuid' => $customer->uuid,
                'channel'   => 'email',
                'title'     => 'VIP Back-in-Stock Notice',
                'message'   => 'Check out new stock arrivals waiting for you.',
                'type'      => 'promotion',
            ])
            ->assertCreated()
            ->assertJsonPath('data.channel', 'email')
            ->assertJsonPath('data.in_app_sent', false)
            ->assertJsonPath('data.email_sent', true);

        // 3. List and manage dispatch logs
        $listResponse = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/notifications/dispatches')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $logUuid = $listResponse->json('data.0.uuid');
        $this->assertNotEmpty($logUuid);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/notifications/dispatches/{$logUuid}")
            ->assertOk();

        $this->assertDatabaseMissing('notification_logs', ['uuid' => $logUuid]);

        // 4. Remove wishlist entry via Admin Monitor and verify product count decrements cleanly
        $product->update(['wishlist_count' => 1]);
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/wishlists/{$wishlist->uuid}")
            ->assertOk();

        $this->assertDatabaseMissing('wishlists', ['uuid' => $wishlist->uuid]);
        $this->assertEquals(0, $product->fresh()->wishlist_count);
    }
}
