<?php

namespace Modules\Vendor\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Notifications\VendorFollowedNotification;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorFollower;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class VendorFollowerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    }

    public function test_customer_follow_toggle_notifies_vendor_and_syncs_follower_counts(): void
    {
        Notification::fake();

        $vendorUser = User::factory()->create(['status' => 'active']);
        $vendorUser->assignRole('vendor');
        $vendor = Vendor::factory()->create([
            'user_id'   => $vendorUser->id,
            'shop_name' => 'Apex Electronics',
            'slug'      => 'apex-electronics',
            'status'    => 'active',
        ]);

        $customer = User::factory()->create(['status' => 'active', 'name' => 'Tariq Customer']);
        $customer->assignRole('customer');

        // 1. Follow store -> increments count, updates cache, and notifies vendor owner
        $this->actingAs($customer, 'sanctum')
            ->postJson("/api/v1/vendors/{$vendor->uuid}/follow")
            ->assertOk()
            ->assertJsonPath('data.following', true)
            ->assertJsonPath('data.followers_count', 1);

        $this->assertEquals(1, $vendor->fresh()->followers_count);
        Notification::assertSentTo($vendorUser, VendorFollowedNotification::class);

        $this->assertDatabaseHas('notification_logs', [
            'context'         => 'vendor_follower_alert',
            'recipient_group' => 'vendor',
            'recipient_id'    => $vendorUser->id,
        ]);

        // 2. Customer following IDs & paginated stores list
        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/following-vendors/ids')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.uuids.0', $vendor->uuid);

        $this->assertTrue(Cache::has("followed_vendor_uuids_v1_user_{$customer->id}"));

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/following-vendors')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'apex-electronics')
            ->assertJsonPath('data.0.followers_count', 1)
            ->assertJsonPath('data.0.is_following', true);

        // 3. Vendor panel followers endpoint shows the customer
        $this->actingAs($vendorUser, 'sanctum')
            ->getJson('/api/v1/vendor/followers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer.name', 'Tariq Customer')
            ->assertJsonPath('summary.total_followers', 1);

        // 4. Unfollow toggles off, decrements count, and sends no new notification
        Notification::fake();
        $this->actingAs($customer, 'sanctum')
            ->postJson("/api/v1/vendors/{$vendor->uuid}/follow")
            ->assertOk()
            ->assertJsonPath('data.following', false)
            ->assertJsonPath('data.followers_count', 0);

        $this->assertEquals(0, $vendor->fresh()->followers_count);
        Notification::assertNothingSent();
    }

    public function test_vendor_cannot_follow_own_store(): void
    {
        Notification::fake();

        $vendorUser = User::factory()->create(['status' => 'active']);
        $vendorUser->assignRole('vendor');
        $vendor = Vendor::factory()->create([
            'user_id' => $vendorUser->id,
            'status'  => 'active',
        ]);

        $this->actingAs($vendorUser, 'sanctum')
            ->postJson("/api/v1/vendors/{$vendor->uuid}/follow")
            ->assertStatus(422);

        Notification::assertNothingSent();
    }

    public function test_admin_can_view_vendor_follower_counts_per_vendor_followers_and_global_monitor(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['vendors.view', 'vendors.manage', 'notifications.send'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }

        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');

        $vendorUser = User::factory()->create(['status' => 'active']);
        $vendorUser->assignRole('vendor');
        $vendor = Vendor::factory()->create([
            'user_id'         => $vendorUser->id,
            'shop_name'       => 'Nexus Audio',
            'status'          => 'active',
            'followers_count' => 1,
        ]);

        $customer = User::factory()->create(['status' => 'active', 'name' => 'Samir Buyer']);
        $customer->assignRole('customer');

        $follow = VendorFollower::create([
            'user_id'             => $customer->id,
            'vendor_id'           => $vendor->id,
            'notify_new_products' => true,
        ]);

        // 1. Admin vendors list exposes followers_count
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/vendors?sort=followers')
            ->assertOk()
            ->assertJsonPath('data.0.followers_count', 1);

        // 2. Per-vendor paginated followers endpoint
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/vendors/{$vendor->uuid}/followers")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer.name', 'Samir Buyer');

        // 3. Global Admin Store Followers Monitor
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/vendor-followers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('summary.total_follows', 1)
            ->assertJsonPath('data.0.user.name', 'Samir Buyer')
            ->assertJsonPath('data.0.vendor.shop_name', 'Nexus Audio');

        // 4. Admin can remove follow entry and keep followers_count in sync
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/vendor-followers/{$follow->uuid}")
            ->assertOk();

        $this->assertDatabaseMissing('vendor_followers', ['uuid' => $follow->uuid]);
        $this->assertEquals(0, $vendor->fresh()->followers_count);
    }
}
