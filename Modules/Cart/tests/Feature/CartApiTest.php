<?php

namespace Modules\Cart\Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use Modules\Product\Models\Product;;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\RecentView;
use Modules\Cart\Models\CompareList;
use Illuminate\Foundation\Testing\RefreshDatabase;

class CartApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'name'   => 'Test Customer',
            'email'  => 'customer-cart@example.com',
            'status' => 'active',
        ]);

        $this->product = Product::factory()->create([
            'name'           => 'Cart Test Product',
            'slug'           => 'cart-test-product',
            'sku'            => 'CART-001',
            'type'           => 'simple',
            'price'          => 100.00,
            'stock_quantity' => 50,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);
    }

    // ─── Cart ─────────────────────────────────────────────────────

    /** @test */
    public function guest_can_create_cart_via_session(): void
    {
        $response = $this->withHeaders(['X-Session-ID' => 'test-session-123'])
            ->getJson('/api/v1/cart');

        $response->assertOk()
            ->assertJsonPath('data.is_empty', true);
    }

    /** @test */
    public function authenticated_user_can_view_cart(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/cart');

        $response->assertOk();
    }

    /** @test */
    public function user_can_add_item_to_cart(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'   => 2,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.item_count', 2);
    }

    /** @test */
    public function client_cannot_override_product_unit_price_in_cart(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'     => 2,
                'unit_price'   => 0.01,
            ]);

        $response->assertCreated();

        $cart = Cart::where('user_id', $this->user->id)->first();
        $item = $cart->items()->first();
        $this->assertEquals(100.00, (float) $item->unit_price);
        $this->assertEquals(200.00, (float) $item->total_price);
    }

    /** @test */
    public function user_cannot_exceed_stock_quantity(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'   => 999, // Exceeds stock of 50
            ]);

        $response->assertStatus(400);
    }

    /** @test */
    public function user_can_update_cart_item_quantity(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'   => 1,
            ]);

        $cart = Cart::where('user_id', $this->user->id)->first();
        $item = $cart->items()->first();

        $response = $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/cart/items/{$item->uuid}", [
                'quantity' => 3,
            ]);

        $response->assertOk();
    }

    /** @test */
    public function user_can_remove_cart_item(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'   => 1,
            ]);

        $cart = Cart::where('user_id', $this->user->id)->first();
        $item = $cart->items()->first();

        $response = $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/cart/items/{$item->uuid}");

        $response->assertStatus(200);
    }

    /** @test */
    public function user_can_clear_cart(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'   => 1,
            ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->deleteJson('/api/v1/cart');

        $response->assertStatus(200);
    }

    // ─── Recently Viewed ──────────────────────────────────────────

    /** @test */
    public function guest_can_track_recently_viewed(): void
    {
        $response = $this->withHeaders(['X-Session-ID' => 'test-session-456'])
            ->postJson("/api/v1/recently-viewed/{$this->product->uuid}");

        $response->assertOk();

        $this->assertDatabaseHas('recent_views', [
            'product_id' => $this->product->id,
            'session_id' => 'test-session-456',
        ]);
    }

    /** @test */
    public function authenticated_user_can_view_recently_viewed(): void
    {
        RecentView::create([
            'user_id'    => $this->user->id,
            'product_uuid' => $this->product->uuid,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/recently-viewed');

        $response->assertOk();
    }

    // ─── Compare List ─────────────────────────────────────────────

    /** @test */
    public function guest_can_add_to_compare_list(): void
    {
        $response = $this->withHeaders(['X-Session-ID' => 'cmp-session'])
            ->postJson("/api/v1/compare/{$this->product->uuid}");

        $response->assertOk();
    }

    /** @test */
    public function authenticated_user_can_view_compare_list(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/compare');

        $response->assertOk();
    }

    /** @test */
    public function user_can_remove_from_compare_list(): void
    {
        // Add first
        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/compare/{$this->product->uuid}");

        // Then remove
        $response = $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/compare/{$this->product->uuid}");

        $response->assertOk();
    }

    /** @test */
    public function user_can_clear_compare_list(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/compare/{$this->product->uuid}");

        $response = $this->actingAs($this->user, 'sanctum')
            ->deleteJson('/api/v1/compare');

        $response->assertStatus(200);
    }

    // ─── Wishlist ─────────────────────────────────────────────────

    /** @test */
    public function authenticated_user_can_view_wishlist(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/wishlist');

        $response->assertOk();
    }

    /** @test */
    public function user_can_toggle_wishlist(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/wishlist', [
                'product_uuid' => $this->product->uuid,
            ]);

        $response->assertOk()
            ->assertJsonPath('data.wishlisted', true);
    }

    /** @test */
    public function unauthenticated_user_cannot_access_wishlist(): void
    {
        $response = $this->getJson('/api/v1/wishlist');
        $response->assertStatus(401);
    }

    /** @test */
    public function authenticated_user_with_sanctum_token_and_session_header_resolves_user_cart(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->withHeaders(['X-Session-ID' => 'browser-session-xyz'])
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'     => 2,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('carts', [
            'user_id' => $this->user->id,
        ]);

        $this->assertDatabaseMissing('carts', [
            'user_id'    => null,
            'session_id' => 'browser-session-xyz',
        ]);
    }

    /** @test */
    public function guest_cart_merges_into_user_cart_with_stock_cap(): void
    {
        $guestSession = 'guest-merge-session-001';

        $this->withHeaders(['X-Session-ID' => $guestSession])
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'     => 30,
            ])
            ->assertCreated();

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'     => 25,
            ])
            ->assertCreated();

        $mergeRes = $this->actingAs($this->user, 'sanctum')
            ->withHeaders(['X-Session-ID' => $guestSession])
            ->postJson('/api/v1/cart/merge');

        $mergeRes->assertOk()
            ->assertJsonPath('data.merged_count', 1)
            ->assertJsonPath('data.cart.item_count', 50); // capped cleanly at product stock_quantity=50

        $this->assertNotEmpty($mergeRes->json('data.warnings'));
    }

    /** @test */
    public function coupon_persists_and_recalculates_on_quantity_update(): void
    {
        \Modules\Promotions\Models\Coupon::create([
            'code'       => 'SAVE10PCT',
            'type'       => 'percentage',
            'value'      => 10,
            'is_active'  => true,
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'     => 2, // 200 subtotal
            ])
            ->assertCreated();

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/coupon', ['code' => 'save10pct'])
            ->assertOk()
            ->assertJsonPath('data.coupon_code', 'SAVE10PCT')
            ->assertJsonPath('data.discount_amount', 20)
            ->assertJsonPath('data.total', 180);

        $item = Cart::where('user_id', $this->user->id)->first()->items()->first();

        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/cart/items/{$item->uuid}", ['quantity' => 4])
            ->assertOk()
            ->assertJsonPath('data.subtotal', 400)
            ->assertJsonPath('data.discount_amount', 40)
            ->assertJsonPath('data.total', 360);
    }

    /** @test */
    public function validate_cart_detects_stock_drops_and_price_updates(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'     => 10,
            ])
            ->assertCreated();

        $this->product->update([
            'stock_quantity' => 4,
            'price'          => 125.00,
        ]);

        $res = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/validate');

        $res->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.cart.item_count', 4)
            ->assertJsonPath('data.cart.subtotal', 500);

        $this->assertCount(2, $res->json('data.warnings'));
    }

    /** @test */
    public function admin_can_monitor_active_and_abandoned_carts(): void
    {
        $admin = User::factory()->create([
            'name'   => 'Super Admin',
            'email'  => 'admin-cart-monitor@example.com',
            'status' => 'active',
        ]);
        $perm = \Modules\Users\Models\Permission::firstOrCreate([
            'name'       => 'products.view',
            'guard_name' => 'web',
        ]);
        $adminRole = \Modules\Users\Models\Role::firstOrCreate([
            'name'       => 'admin',
            'guard_name' => 'web',
        ]);
        $adminRole->givePermissionTo($perm);
        $admin->assignRole($adminRole);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity'     => 2,
            ])
            ->assertCreated();

        $res = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/carts');

        $res->assertOk()
            ->assertJsonPath('summary.active_carts', 1)
            ->assertJsonPath('summary.customer_carts', 1)
            ->assertJsonPath('summary.potential_revenue', 200);
    }
}
