<?php

namespace Modules\Promotions\Tests\Feature;

use App\Jobs\CleanExpiredCarts;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;
use Modules\Catalog\Models\Category;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\OrderService;
use Modules\Product\Models\Product;
use Modules\Promotions\Models\FlashSaleItem;
use Modules\Promotions\Models\FlashSaleReservation;
use Modules\Promotions\Models\Promotion;
use Modules\Promotions\Services\FlashSaleService;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * P6 — the pool is wired into the real stock path: cart lines claim units,
 * checkout refuses lines its claim cannot cover, and cancelling, refunding or
 * abandoning the cart gives the units back.
 */
class FlashSaleCartIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private FlashSaleItem $pool;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        $vendor = Vendor::factory()->create(['status' => 'active']);
        $category = Category::factory()->create();

        $this->product = Product::factory()->create([
            'vendor_id' => $vendor->id,
            'category_id' => $category->id,
            'status' => 'active',
            'price' => 100,
            'manage_stock' => true,
            'stock_quantity' => 100,
            'stock_status' => 'in_stock',
        ]);

        $sale = Promotion::create([
            'name' => 'Flash Weekend',
            'type' => 'flash_sale',
            'discount_type' => 'percentage',
            'discount_value' => 30,
            'applies_to' => 'all',
            'is_active' => true,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
        ]);

        $this->pool = FlashSaleItem::create([
            'promotion_id' => $sale->id,
            'product_id' => $this->product->id,
            'variant_id' => null,
            'sale_price' => 70,
            'stock_pool' => 5,
            'sold_count' => 0,
            'per_user_limit' => 10,
            'is_active' => true,
        ]);

        $this->customer = $this->user('Buyer', 'flash-buyer@example.com');
    }

    private function user(string $name, string $email): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'phone' => '+88019' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        $user->assignRole('customer');

        return $user;
    }

    private function addToCart(int $quantity, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->customer, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_uuid' => $this->product->uuid,
                'quantity' => $quantity,
            ]);
    }

    private function checkout(User $user)
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'address_line' => '123 Test St',
                'city' => 'Dhaka',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cod',
        ]);
    }

    public function test_adding_a_flash_product_to_the_cart_claims_pool_units(): void
    {
        $this->addToCart(2)->assertCreated();

        $this->assertSame(2, $this->pool->fresh()->sold_count);
        $this->assertSame(3, $this->pool->fresh()->remaining);

        $item = CartItem::firstOrFail();
        $reservation = FlashSaleReservation::firstOrFail();

        $this->assertSame($item->id, $reservation->cart_item_id);
        $this->assertSame(2, (int) $reservation->quantity);
        $this->assertSame('reserved', $reservation->status);
    }

    public function test_a_cart_cannot_claim_more_than_the_pool_holds(): void
    {
        $this->addToCart(6)->assertStatus(422);

        $this->assertSame(0, $this->pool->fresh()->sold_count);
        $this->assertSame(0, CartItem::count());
    }

    public function test_reducing_the_quantity_returns_units_to_the_pool(): void
    {
        $this->addToCart(3)->assertCreated();
        $item = CartItem::firstOrFail();

        $this->actingAs($this->customer, 'sanctum')
            ->putJson("/api/v1/cart/items/{$item->uuid}", ['quantity' => 1])
            ->assertOk();

        $this->assertSame(1, $this->pool->fresh()->sold_count);
        $this->assertSame(1, (int) FlashSaleReservation::firstOrFail()->quantity);
    }

    public function test_removing_the_item_returns_units_to_the_pool(): void
    {
        $this->addToCart(3)->assertCreated();
        $item = CartItem::firstOrFail();

        $this->actingAs($this->customer, 'sanctum')
            ->deleteJson("/api/v1/cart/items/{$item->uuid}")
            ->assertOk();

        $this->assertSame(0, $this->pool->fresh()->sold_count);
        $this->assertSame('released', FlashSaleReservation::firstOrFail()->status);
    }

    public function test_checkout_refuses_a_cart_line_the_pool_cannot_cover(): void
    {
        // Another shopper already holds the whole pool.
        $this->addToCart(5)->assertCreated();
        $this->assertSame(0, $this->pool->fresh()->remaining);

        // A cart row written straight to the DB (no reservation) must not slip through.
        $cart = Cart::where('user_id', $this->customer->id)->firstOrFail();
        $cart->items()->create([
            'product_id' => $this->product->id,
            'quantity' => 2,
            'unit_price' => 100,
            'total_price' => 200,
        ]);

        $this->checkout($this->customer)->assertStatus(422);

        $this->assertSame(0, Order::count());
    }

    public function test_checkout_turns_the_cart_hold_into_an_order_hold(): void
    {
        $this->addToCart(2)->assertCreated();

        $this->checkout($this->customer)->assertCreated();

        $this->assertSame(2, $this->pool->fresh()->sold_count);

        $reservation = FlashSaleReservation::firstOrFail();
        $this->assertSame('consumed', $reservation->status);
        $this->assertNotNull($reservation->order_id);
        $this->assertSame(0, CartItem::count());
    }

    public function test_cancelling_an_order_returns_its_pool_units(): void
    {
        $this->addToCart(2)->assertCreated();
        $this->checkout($this->customer)->assertCreated();

        $order = Order::firstOrFail();
        app(OrderService::class)->cancelOrder($order, 'Changed mind');

        $this->assertSame(0, $this->pool->fresh()->sold_count);
        $this->assertSame('released', FlashSaleReservation::firstOrFail()->status);
    }

    public function test_refunding_an_order_returns_its_pool_units(): void
    {
        $this->addToCart(2)->assertCreated();
        $this->checkout($this->customer)->assertCreated();

        $order = Order::firstOrFail();
        // A shipped order is refundable per the status machine.
        $order->update(['status' => 'shipped']);

        app(OrderService::class)->refundOrder($order, 'Damaged in transit');

        $this->assertSame(0, $this->pool->fresh()->sold_count);
        $this->assertSame('released', FlashSaleReservation::firstOrFail()->status);
    }

    public function test_the_abandoned_cart_sweep_returns_expired_holds(): void
    {
        $this->addToCart(3)->assertCreated();

        FlashSaleReservation::query()->update(['expires_at' => now()->subMinute()]);

        app(CleanExpiredCarts::class)->handle(app(FlashSaleService::class));

        $this->assertSame(0, $this->pool->fresh()->sold_count);
        $this->assertSame('released', FlashSaleReservation::firstOrFail()->status);
    }

    public function test_deleting_an_expired_guest_cart_returns_its_hold(): void
    {
        $guestCart = Cart::create([
            'session_id' => Str::random(40),
            'expires_at' => now()->subDay(),
        ]);

        $guestCart->items()->create([
            'product_id' => $this->product->id,
            'quantity' => 2,
            'unit_price' => 100,
            'total_price' => 200,
        ]);

        $reservation = app(FlashSaleService::class)->syncCartLine($guestCart->items()->first(), 2, null);
        $this->assertSame(2, $this->pool->fresh()->sold_count);

        app(CleanExpiredCarts::class)->handle(app(FlashSaleService::class));

        $this->assertSame(0, $this->pool->fresh()->sold_count);
        $this->assertSame('released', $reservation->fresh()->status);
        $this->assertNull(Cart::find($guestCart->id));
    }
}
