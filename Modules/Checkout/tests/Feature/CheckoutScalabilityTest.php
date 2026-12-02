<?php

namespace Modules\Checkout\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Cart\Models\Cart;
use Modules\Checkout\Models\CheckoutIdempotencyKey;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Invoice;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderPackage;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Services\PaymentGatewayService;
use Modules\Product\Models\Product;
use Modules\Promotions\Models\Coupon;
use Modules\Promotions\Models\CouponUsage;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\ShippingRate;
use Modules\Shipping\Models\ShippingZone;
use Modules\Shipping\Services\ShippingService;
use Modules\Vendor\Models\Vendor;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckoutScalabilityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function sequence_generator_scales_past_one_million_orders_without_truncation_or_collision(): void
    {
        $year = now()->format('Y');

        Order::create([
            'order_number'           => "ORD-{$year}-999999",
            'status'                 => 'pending',
            'subtotal'               => 100,
            'total_amount'           => 100,
            'shipping_name'          => 'Seed Order',
            'shipping_phone'         => '01700000000',
            'shipping_address_line1' => 'Dhaka',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
        ]);

        $oneMillion = Order::generateOrderNumber();
        $oneMillionOne = Order::generateOrderNumber();

        $this->assertSame("ORD-{$year}-1000000", $oneMillion);
        $this->assertSame("ORD-{$year}-1000001", $oneMillionOne);

        $inv1 = Invoice::generateInvoiceNumber();
        $inv2 = Invoice::generateInvoiceNumber();
        $this->assertSame("INV-{$year}-000001", $inv1);
        $this->assertSame("INV-{$year}-000002", $inv2);

        $pkg1 = OrderPackage::generatePackageNumber();
        $pkg2 = OrderPackage::generatePackageNumber();
        $this->assertSame("PKG-{$year}-000001", $pkg1);
        $this->assertSame("PKG-{$year}-000002", $pkg2);
    }

    #[Test]
    public function dynamic_shipping_zone_rates_work_in_shipping_options_preview_and_checkout(): void
    {
        ShippingService::clearRateCache();

        $courier = Courier::create([
            'name'       => 'Express Courier',
            'slug'       => 'express-courier',
            'is_active'  => true,
        ]);

        $zone = ShippingZone::create([
            'name'      => 'Dhaka Metro',
            'countries' => ['Bangladesh'],
            'cities'    => ['Dhaka'],
            'is_active' => true,
        ]);

        $rate = ShippingRate::create([
            'shipping_zone_id'   => $zone->id,
            'courier_id'         => $courier->id,
            'name'               => 'Same Day Dhaka',
            'method'             => 'express',
            'base_rate'          => 85.00,
            'rate_per_kg'        => 10.00,
            'rate_per_item'      => 0,
            'estimated_days_min' => 1,
            'estimated_days_max' => 1,
            'is_active'          => true,
        ]);

        $user = User::factory()->create(['status' => 'active', 'phone' => '01700000001']);
        $product = Product::create([
            'name'           => 'Zone Product',
            'slug'           => 'zone-product',
            'sku'            => 'ZONE-001',
            'type'           => 'simple',
            'price'          => 500.00,
            'weight'         => 1.5,
            'stock_quantity' => 20,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);

        $cart = Cart::create(['user_id' => $user->id]);
        $cart->items()->create([
            'product_id'  => $product->id,
            'quantity'    => 2, // 3.0 kg total -> 85 + (3 * 10) = 115.00
            'unit_price'  => 500.00,
            'total_price' => 1000.00,
        ]);

        $optionsRes = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/checkout/shipping-options?country=Bangladesh&city=Dhaka');

        $optionsRes->assertOk()
            ->assertJsonPath('data.0.methods.0.rate_uuid', $rate->uuid)
            ->assertJsonPath('data.0.methods.0.cost', 115);

        $previewRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout/preview', [
                'shipping_address'   => ['city' => 'Dhaka', 'country' => 'Bangladesh', 'address_line1' => 'Road 1'],
                'shipping_rate_uuid' => $rate->uuid,
                'payment_method'     => 'cod',
            ]);

        $previewRes->assertOk()
            ->assertJsonPath('data.shipping_total', 115);

        $checkoutRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address'   => ['city' => 'Dhaka', 'country' => 'Bangladesh', 'address_line1' => 'Road 1'],
                'shipping_rate_uuid' => $rate->uuid,
                'payment_method'     => 'cod',
            ]);

        $checkoutRes->assertCreated()
            ->assertJsonPath('data.orders.0.shipping_charge', 115);
    }

    #[Test]
    public function multi_vendor_checkout_records_single_coupon_usage_and_splits_discount_without_drift(): void
    {
        $user = User::factory()->create(['status' => 'active', 'phone' => '01700000002']);
        $vendorOwner1 = User::factory()->create(['status' => 'active']);
        $vendorOwner2 = User::factory()->create(['status' => 'active']);

        $vendor1 = Vendor::create([
            'user_id'   => $vendorOwner1->id,
            'shop_name' => 'Alpha Shop',
            'slug'      => 'alpha-shop',
            'status'    => 'active',
        ]);
        $vendor2 = Vendor::create([
            'user_id'   => $vendorOwner2->id,
            'shop_name' => 'Beta Shop',
            'slug'      => 'beta-shop',
            'status'    => 'active',
        ]);

        $product1 = Product::create([
            'vendor_id'      => $vendor1->id,
            'name'           => 'Vendor 1 Item',
            'slug'           => 'v1-item',
            'sku'            => 'V1-001',
            'type'           => 'simple',
            'price'          => 100.00,
            'stock_quantity' => 10,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);
        $product2 = Product::create([
            'vendor_id'      => $vendor2->id,
            'name'           => 'Vendor 2 Item',
            'slug'           => 'v2-item',
            'sku'            => 'V2-001',
            'type'           => 'simple',
            'price'          => 200.00,
            'stock_quantity' => 10,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);

        $coupon = Coupon::create([
            'code'                 => 'SAVE100',
            'type'                 => 'fixed',
            'value'                => 100.00,
            'usage_limit'          => 5,
            'usage_limit_per_user' => 1,
            'used_count'           => 0,
            'is_active'            => true,
            'starts_at'            => null,
        ]);

        $cart = Cart::create([
            'user_id'     => $user->id,
            'coupon_id'   => $coupon->id,
            'coupon_code' => $coupon->code,
        ]);
        $cart->items()->create(['product_id' => $product1->id, 'quantity' => 1, 'unit_price' => 100, 'total_price' => 100]);
        $cart->items()->create(['product_id' => $product2->id, 'quantity' => 1, 'unit_price' => 200, 'total_price' => 200]);

        $res = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => ['address_line1' => 'House 1', 'city' => 'Dhaka', 'country' => 'USA'],
                'payment_method'   => 'cod',
            ]);

        $res->assertCreated();
        $orders = Order::orderBy('id')->get();
        $this->assertCount(2, $orders);

        // Sum of split vendor discounts equals exact coupon discount (33.33 + 66.67 = 100.00)
        $this->assertEquals(100.00, round((float) $orders->sum('discount_amount'), 2));
        $this->assertSame(1, $coupon->fresh()->used_count);
        $this->assertSame(1, CouponUsage::where('coupon_id', $coupon->id)->where('user_id', $user->id)->count());
    }

    #[Test]
    public function idempotency_key_mismatch_rejects_different_payload_with_422(): void
    {
        $user = User::factory()->create(['status' => 'active', 'phone' => '01700000003']);
        $product = Product::create([
            'name'           => 'Idemp Product',
            'slug'           => 'idemp-product',
            'sku'            => 'IDEMP-001',
            'type'           => 'simple',
            'price'          => 150.00,
            'stock_quantity' => 10,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);

        $cart = Cart::create(['user_id' => $user->id]);
        $cart->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 150, 'total_price' => 150]);

        $key = 'same-key-diff-payload';
        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/checkout', [
                'shipping_address' => ['address_line1' => 'Addr A', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
                'payment_method'   => 'cod',
            ])
            ->assertCreated();

        // Re-populate cart and try reusing the same key with a different shipping address
        $cart->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 150, 'total_price' => 150]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/checkout', [
                'shipping_address' => ['address_line1' => 'Addr B', 'city' => 'Chattogram', 'country' => 'Bangladesh'],
                'payment_method'   => 'cod',
            ])
            ->assertStatus(422);
    }

    #[Test]
    public function prune_idempotency_keys_command_deletes_expired_records_only(): void
    {
        $user = User::factory()->create(['status' => 'active']);

        CheckoutIdempotencyKey::create([
            'user_id'         => $user->id,
            'idempotency_key' => 'expired-key',
            'status'          => 'completed',
            'expires_at'      => now()->subMinute(),
        ]);

        CheckoutIdempotencyKey::create([
            'user_id'         => $user->id,
            'idempotency_key' => 'active-key',
            'status'          => 'completed',
            'expires_at'      => now()->addHour(),
        ]);

        $this->artisan('checkout:prune-idempotency-keys')
            ->assertSuccessful();

        $this->assertDatabaseMissing('checkout_idempotency_keys', ['idempotency_key' => 'expired-key']);
        $this->assertDatabaseHas('checkout_idempotency_keys', ['idempotency_key' => 'active-key']);
    }

    #[Test]
    public function release_unpaid_reservations_command_cancels_expired_online_orders_and_frees_stock(): void
    {
        app(PaymentGatewayService::class)->ensureDefaultsSeeded();
        PaymentGateway::where('code', 'stripe')->update(['is_active' => true]);

        $user = User::factory()->create(['status' => 'active']);
        $product = Product::create([
            'name'           => 'Online Pay Item',
            'slug'           => 'online-pay-item',
            'sku'            => 'ONL-001',
            'type'           => 'simple',
            'price'          => 300.00,
            'stock_quantity' => 10,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);

        $cart = Cart::create(['user_id' => $user->id]);
        $cart->items()->create(['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 300, 'total_price' => 900]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout', [
                'shipping_address' => ['address_line1' => 'Road 9', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
                'payment_method'   => 'stripe',
            ])
            ->assertCreated();

        $this->assertSame(7, $product->fresh()->stock_quantity);
        $stockRow = WarehouseStock::where('product_id', $product->id)->firstOrFail();
        $this->assertSame(3, $stockRow->reserved_quantity);

        $order = Order::firstOrFail();
        // Backdate order past the 30-minute reservation TTL
        Order::withoutTimestamps(fn () => $order->forceFill(['created_at' => now()->subMinutes(45)])->save());

        $this->artisan('checkout:release-unpaid-reservations --minutes=30')
            ->assertSuccessful();

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled->value, $order->status);
        $this->assertSame('released', $order->stock_reservation_status);
        $this->assertSame('payment_timeout', $order->cancellation_source);
        $this->assertSame(10, $product->fresh()->stock_quantity);
        $this->assertSame(0, $stockRow->fresh()->reserved_quantity);
    }
}
