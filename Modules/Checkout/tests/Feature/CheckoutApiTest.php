<?php

namespace Modules\Checkout\Tests\Feature;

use App\Models\User;
use Modules\Product\Models\Product;
use Tests\TestCase;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;
use Illuminate\Foundation\Testing\RefreshDatabase;

class CheckoutApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Product $product;
    private Cart $cart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'name'   => 'Checkout User',
            'email'  => 'checkout@example.com',
            'status' => 'active',
        ]);

        $this->product = Product::create([
            'name'               => 'Checkout Test Product',
            'slug'               => 'checkout-test',
            'sku'                => 'CHK-001',
            'type'               => 'simple',
            'price'              => 100.00,
            'sale_price'         => null,
            'stock_quantity'     => 50,
            'low_stock_threshold'=> 5,
            'manage_stock'       => true,
            'stock_status'       => 'in_stock',
            'status'             => 'active',
        ]);

        // Create cart directly (avoid auto-discovery issues with module-intersecting factories)
        $this->cart = Cart::create([
            'user_id' => $this->user->id,
        ]);

        $this->cart->items()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 2,
            'unit_price'  => 100.00,
            'total_price' => 200.00,
        ]);
    }

    /** @test */
    public function authenticated_user_can_preview_order(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout/preview');

        $response->assertOk()
            ->assertJsonStructure([
                'success',
                'data' => ['subtotal', 'grand_total', 'item_count', 'items_by_vendor'],
            ]);
    }

    /** @test */
    public function authenticated_user_can_process_checkout(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => [
                    'address_line' => '123 Test St',
                    'city'         => 'Dhaka',
                    'country'      => 'Bangladesh',
                ],
                'payment_method' => 'cod',
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true);
    }

    /** @test */
    public function checkout_requires_shipping_address(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'payment_method' => 'cod',
            ]);

        $response->assertStatus(422);
    }

    /** @test */
    public function empty_cart_returns_error(): void
    {
        $this->cart->items()->delete();

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => 'Test Address',
                'payment_method'   => 'cod',
            ]);

        $response->assertStatus(400);
    }

    /** @test */
    public function unauthenticated_user_cannot_checkout(): void
    {
        $response = $this->postJson('/api/v1/checkout', [
            'shipping_address' => 'Test Address',
        ]);

        $response->assertStatus(401);
    }

    /** @test */
    public function user_can_get_shipping_options(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/checkout/shipping-options');

        $response->assertOk();
    }

    /** @test */
    public function user_can_calculate_tax(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout/calculate-tax', [
                'country' => 'Bangladesh',
            ]);

        $response->assertOk()
            ->assertJsonStructure([
                'data' => ['subtotal', 'tax_rate', 'tax_amount'],
            ]);
    }

    /** @test */
    public function order_clears_cart_after_checkout(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => '123 Test St',
                'payment_method'   => 'cod',
            ]);

        $this->assertDatabaseMissing('cart_items', [
            'cart_id' => $this->cart->id,
        ]);
    }

    /** @test */
    public function checkout_decrements_product_stock(): void
    {
        $initialStock = $this->product->stock_quantity;

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => '123 Test St',
                'payment_method'   => 'cod',
            ]);

        $this->assertEquals(
            $initialStock - 2,
            $this->product->fresh()->stock_quantity
        );
    }

    /** @test */
    public function checkout_ignores_manipulated_cart_item_price_and_uses_db_price(): void
    {
        $this->cart->items()->update(['unit_price' => 0.01, 'total_price' => 0.02]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => ['address_line' => '123 Test St', 'city' => 'Dhaka', 'country' => 'USA'],
                'payment_method'   => 'cod',
            ]);

        $response->assertCreated();
        $order = \Modules\Orders\Models\Order::first();
        $this->assertEquals(200.00, (float) $order->subtotal);
    }

    /** @test */
    public function checkout_fails_when_product_stock_is_insufficient(): void
    {
        $this->product->update(['stock_quantity' => 1]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => '123 Test St',
                'payment_method'   => 'cod',
            ]);

        $response->assertStatus(400);
    }

    /** @test */
    public function checkout_with_saved_address_uuid_snapshots_address_line1_and_creates_cod_payment(): void
    {
        $address = \Modules\Auth\Models\Address::create([
            'user_id'        => $this->user->id,
            'label'          => 'home',
            'recipient_name' => 'Test Recipient',
            'phone'          => '01712345678',
            'address_line1'  => 'Road 11, House 42',
            'city'           => 'Dhaka',
            'country'        => 'Bangladesh',
            'is_default'     => true,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'address_uuid'   => $address->uuid,
                'payment_method' => 'cod',
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.payment_method', 'cod')
            ->assertJsonPath('data.payment_status', 'pending');

        $order = \Modules\Orders\Models\Order::first();
        $this->assertNotNull($order);
        $this->assertEquals('Test Recipient', $order->shipping_name);
        $this->assertEquals('01712345678', $order->shipping_phone);
        $this->assertEquals('Road 11, House 42', $order->shipping_address_line1);

        $this->assertDatabaseHas('payments', [
            'order_id'       => $order->id,
            'gateway'        => 'cod',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
        ]);
        $this->assertEquals(2, $this->product->fresh()->total_sold);
    }

    /** @test */
    public function checkout_idempotency_key_replays_response_without_duplicate_order_or_double_stock_deduction(): void
    {
        $initialStock = $this->product->stock_quantity;
        $key = 'chk-replay-test-123';

        $first = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/checkout', [
                'shipping_address' => '123 Test St',
                'payment_method'   => 'cod',
            ]);

        $first->assertCreated();
        $firstOrderNumber = $first->json('data.orders.0.order_number');

        $second = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/checkout', [
                'shipping_address' => '123 Test St',
                'payment_method'   => 'cod',
            ]);

        $second->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.orders.0.order_number', $firstOrderNumber);

        $this->assertEquals(1, \Modules\Orders\Models\Order::count());
        $this->assertEquals($initialStock - 2, $this->product->fresh()->stock_quantity);
    }

    /** @test */
    public function checkout_rejects_disabled_payment_gateway_and_enforces_cod_limits(): void
    {
        // Stripe is disabled by default
        $disabledRes = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => '123 Test St',
                'payment_method'   => 'stripe',
            ]);
        $disabledRes->assertStatus(422);

        // Enforce low COD maximum limit via gateway config
        app(\Modules\Payments\Services\PaymentGatewayService::class)->ensureDefaultsSeeded();
        \Modules\Payments\Models\PaymentGateway::where('code', 'cod')->update([
            'max_order_amount' => 50.00,
        ]);
        \Illuminate\Support\Facades\Cache::forget(\Modules\Payments\Models\PaymentGateway::CACHE_KEY_PUBLIC);

        $overLimitRes = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => '123 Test St',
                'payment_method'   => 'cod',
            ]);
        $overLimitRes->assertStatus(422);
    }
}
