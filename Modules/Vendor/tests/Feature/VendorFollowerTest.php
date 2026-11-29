<?php

namespace Modules\Vendor\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Notifications\VendorFollowedNotification;
use Modules\Vendor\Models\Vendor;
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
}
