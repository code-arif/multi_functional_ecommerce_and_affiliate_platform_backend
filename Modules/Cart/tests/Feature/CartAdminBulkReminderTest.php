<?php

namespace Modules\Cart\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;
use Modules\Notifications\Emails\CustomerAlertMail;
use Modules\Notifications\Models\NotificationLog;
use Modules\Notifications\Notifications\CustomerAlertNotification;
use Modules\Product\Models\Product;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CartAdminBulkReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        foreach (['products.view', 'products.delete', 'notifications.send'] as $permName) {
            $perm = Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
            $adminRole->givePermissionTo($perm);
        }

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('admin');
    }

    public function test_admin_can_send_bulk_cart_reminders_via_in_app_and_email(): void
    {
        Notification::fake();
        Mail::fake();

        $product = Product::factory()->create(['status' => 'active', 'price' => 500]);

        $alice = User::factory()->create(['name' => 'Alice Buyer', 'email' => 'alice@example.com', 'status' => 'active']);
        $alice->assignRole('customer');
        $cartA = Cart::create(['user_id' => $alice->id, 'last_activity_at' => now()->subHours(26)]);
        CartItem::create([
            'cart_id'     => $cartA->id,
            'product_id'  => $product->id,
            'quantity'    => 2,
            'unit_price'  => 500,
            'total_price' => 1000,
        ]);

        $bob = User::factory()->create(['name' => 'Bob Shopper', 'email' => 'bob@example.com', 'status' => 'active']);
        $bob->assignRole('customer');
        $cartB = Cart::create(['user_id' => $bob->id, 'last_activity_at' => now()->subHours(30)]);
        CartItem::create([
            'cart_id'     => $cartB->id,
            'product_id'  => $product->id,
            'quantity'    => 1,
            'unit_price'  => 500,
            'total_price' => 500,
        ]);

        $guestCart = Cart::create(['session_id' => 'guest-session-123', 'last_activity_at' => now()->subHours(25)]);
        CartItem::create([
            'cart_id'     => $guestCart->id,
            'product_id'  => $product->id,
            'quantity'    => 1,
            'unit_price'  => 500,
            'total_price' => 500,
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/carts/bulk-notify', [
                'cart_uuids' => [$cartA->uuid, $cartB->uuid, $guestCart->uuid],
                'channel'    => 'both',
                'title'      => 'Hi {name}, complete your order',
                'message'    => 'You have {count} item(s) worth ৳{total} waiting in your cart.',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.sent_count', 2)
            ->assertJsonPath('data.in_app_count', 2)
            ->assertJsonPath('data.email_count', 2)
            ->assertJsonPath('data.skipped_guest_count', 1);

        Notification::assertSentTo($alice, CustomerAlertNotification::class, function ($n) {
            return $n->title === 'Hi Alice Buyer, complete your order'
                && str_contains($n->message, '2 item(s)')
                && str_contains($n->message, '1,000.00');
        });
        Notification::assertSentTo($bob, CustomerAlertNotification::class);

        // CustomerAlertMail implements ShouldQueue, so it is queued rather than sent inline.
        Mail::assertQueued(CustomerAlertMail::class, fn ($m) => $m->hasTo('alice@example.com') && $m->context === 'abandoned_cart_recovery');
        Mail::assertQueued(CustomerAlertMail::class, fn ($m) => $m->hasTo('bob@example.com') && $m->context === 'abandoned_cart_recovery');

        $this->assertEquals(2, NotificationLog::where('context', 'abandoned_cart_recovery')->count());
    }

    public function test_bulk_notify_returns_422_when_only_guest_carts_are_selected(): void
    {
        $product = Product::factory()->create(['status' => 'active', 'price' => 250]);
        $guestCart = Cart::create(['session_id' => 'guest-only-xyz']);
        CartItem::create([
            'cart_id'     => $guestCart->id,
            'product_id'  => $product->id,
            'quantity'    => 1,
            'unit_price'  => 250,
            'total_price' => 250,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/carts/bulk-notify', [
                'cart_uuids' => [$guestCart->uuid],
                'channel'    => 'both',
                'title'      => 'Cart reminder',
                'message'    => 'Complete checkout now',
            ])
            ->assertStatus(422);
    }

    public function test_admin_can_bulk_delete_selected_customer_and_guest_carts(): void
    {
        $product = Product::factory()->create(['status' => 'active', 'price' => 300]);

        $customer = User::factory()->create(['status' => 'active']);
        $customer->assignRole('customer');

        $cart1 = Cart::create(['user_id' => $customer->id]);
        $cart2 = Cart::create(['session_id' => 'guest-del-2']);
        $cartKeep = Cart::create(['session_id' => 'guest-keep-3']);

        foreach ([$cart1, $cart2, $cartKeep] as $cart) {
            CartItem::create([
                'cart_id'     => $cart->id,
                'product_id'  => $product->id,
                'quantity'    => 1,
                'unit_price'  => 300,
                'total_price' => 300,
            ]);
        }

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/carts/bulk-delete', [
                'cart_uuids' => [$cart1->uuid, $cart2->uuid],
            ])
            ->assertOk()
            ->assertJsonPath('data.deleted_count', 2);

        $this->assertDatabaseMissing('carts', ['id' => $cart1->id]);
        $this->assertDatabaseMissing('carts', ['id' => $cart2->id]);
        $this->assertDatabaseMissing('cart_items', ['cart_id' => $cart1->id]);
        $this->assertDatabaseMissing('cart_items', ['cart_id' => $cart2->id]);
        $this->assertDatabaseHas('carts', ['id' => $cartKeep->id]);
    }
}
