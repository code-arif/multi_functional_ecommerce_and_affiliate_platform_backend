<?php

namespace Modules\Checkout\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Cart\Models\Cart;
use Modules\Finance\Models\TaxClass;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Product\Models\Product;
use Modules\Promotions\Models\Coupon;
use Modules\Vendor\Models\Vendor;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * T3: order creation freezes the tax on every line.
 *
 * The order-level amount is the source of truth (it is what the customer is charged), so
 * the lines are derived from it with an integer-cent split and the remainder on the last
 * line. These tests pin three things that must never drift: the snapshot matches the
 * charge, the lines sum exactly to the order, and the bean-counting of the split does not
 * depend on rounding luck.
 *
 * The base is post-discount (D1, implemented in T4): the coupon reduces what is taxed, and
 * the discount itself is distributed across the lines in cents so the line bases add up to
 * `subtotal - discount` exactly.
 */
class PerLineTaxSnapshotTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function every_line_records_the_tax_the_order_charged(): void
    {
        $user = $this->customer();
        $product = $this->product('Single Item', 'SINGLE-001', 100.00, 50);
        $cart = $this->cartFor($user);
        $cart->items()->create([
            'product_id'  => $product->id,
            'quantity'    => 2,
            'unit_price'  => 100.00,
            'total_price' => 200.00,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout', $this->checkoutPayload())
            ->assertCreated();

        $order = Order::sole();
        $line = OrderItem::where('order_id', $order->id)->sole();

        // BD is 5% (seeded as data), subtotal 200.00 -> 10.00.
        $this->assertEqualsWithDelta(10.00, (float) $order->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(0.05, (float) $order->tax_rate, 0.00005, 'The order records the rate actually charged.');

        $this->assertEqualsWithDelta(200.00, (float) $line->taxable_amount, 0.0001, 'No coupon, so the taxable base is the line total.');
        $this->assertEqualsWithDelta(0.05, (float) $line->tax_rate, 0.00005);
        $this->assertEqualsWithDelta(10.00, (float) $line->tax_amount, 0.0001);
        $this->assertSame(
            (int) TaxClass::where('code', 'standard')->value('id'),
            (int) $line->tax_class_id,
            'The line names the class the rate resolved from.'
        );

        // The charge itself must not have moved: subtotal + shipping + tax - discount.
        $this->assertEqualsWithDelta(
            round((float) $order->subtotal + (float) $order->shipping_charge + (float) $order->tax_amount - (float) $order->discount_amount + (float) $order->payment_fee, 2),
            (float) $order->total_amount,
            0.0001
        );
    }

    #[Test]
    public function the_rounding_remainder_lands_on_the_last_line_and_the_sum_is_exact(): void
    {
        $user = $this->customer();
        $cart = $this->cartFor($user, 'ROUND10');

        // A 10.00 coupon over 33.33 / 33.33 / 33.34 leaves 30.00 of taxable value on each
        // line, so the 4.50 of tax divides evenly - the remainder rule still has to hold
        // to the cent on both the discount split and the tax split.
        foreach ([['A', 'RND-A', 33.33], ['B', 'RND-B', 33.33], ['C', 'RND-C', 33.34]] as [$name, $sku, $price]) {
            $product = $this->product($name, $sku, $price, 10);
            $cart->items()->create([
                'product_id'  => $product->id,
                'quantity'    => 1,
                'unit_price'  => $price,
                'total_price' => $price,
            ]);
        }

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout', $this->checkoutPayload())
            ->assertCreated();

        $order = Order::sole();
        $lines = OrderItem::where('order_id', $order->id)->orderBy('id')->get();

        $this->assertCount(3, $lines);
        $this->assertEqualsWithDelta(100.00, (float) $order->subtotal, 0.0001);
        // D1: the coupon reduces the taxable base, so 5% of 90.00, not of 100.00.
        $this->assertEqualsWithDelta(4.50, (float) $order->tax_amount, 0.0001);

        foreach ($lines as $line) {
            $this->assertEqualsWithDelta(30.00, (float) $line->taxable_amount, 0.0001, 'Each 33.33 line lost 3.33 of the 10.00 coupon.');
            $this->assertEqualsWithDelta(0.05, (float) $line->tax_rate, 0.00005);
        }

        $this->assertEqualsWithDelta(1.50, (float) $lines[0]->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(1.50, (float) $lines[1]->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(1.50, (float) $lines[2]->tax_amount, 0.0001);

        // To the cent, not within a tolerance.
        $this->assertSame(450, $this->centSum($lines));
        $this->assertSame(450, (int) round(((float) $order->tax_amount) * 100));

        // Coupon 10.00 off, shipping 60.00 (below the free-shipping threshold), tax 4.50.
        $this->assertEqualsWithDelta(10.00, (float) $order->discount_amount, 0.0001);
        $this->assertEqualsWithDelta(60.00, (float) $order->shipping_charge, 0.0001);
        $this->assertEqualsWithDelta(154.50, (float) $order->total_amount, 0.0001);
    }

    #[Test]
    public function quote_and_charge_agree_and_every_vendor_order_balances(): void
    {
        $user = $this->customer();

        $vendor1 = Vendor::create([
            'user_id'   => User::factory()->create(['status' => 'active'])->id,
            'shop_name' => 'Alpha Shop',
            'slug'      => 'alpha-shop-tax',
            'status'    => 'active',
        ]);
        $vendor2 = Vendor::create([
            'user_id'   => User::factory()->create(['status' => 'active'])->id,
            'shop_name' => 'Beta Shop',
            'slug'      => 'beta-shop-tax',
            'status'    => 'active',
        ]);

        $cart = $this->cartFor($user, 'SPLIT100');

        foreach ([['Alpha Item', 'SPLIT-A', 100.00, $vendor1->id], ['Beta Item', 'SPLIT-B', 200.00, $vendor2->id]] as [$name, $sku, $price, $vendorId]) {
            $product = $this->product($name, $sku, $price, 10, $vendorId);
            $cart->items()->create([
                'product_id'  => $product->id,
                'quantity'    => 1,
                'unit_price'  => $price,
                'total_price' => $price,
            ]);
        }

        $preview = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout/preview', ['shipping_address' => $this->address(), 'payment_method' => 'cod'])
            ->assertOk()
            ->json('data');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout', $this->checkoutPayload())
            ->assertCreated();

        $orders = Order::orderBy('id')->get();
        $this->assertCount(2, $orders, 'One order per vendor.');

        // Quote and charge must agree on every headline figure.
        $this->assertEqualsWithDelta((float) $preview['subtotal'], (float) $orders->sum('subtotal'), 0.01);
        $this->assertEqualsWithDelta((float) $preview['tax_total'], (float) $orders->sum('tax_amount'), 0.01);
        $this->assertEqualsWithDelta((float) $preview['discount_total'], (float) $orders->sum('discount_amount'), 0.01);
        $this->assertEqualsWithDelta((float) $preview['grand_total'], (float) $orders->sum('total_amount'), 0.01);

        // 100.00 of coupon leaves 200.00 taxable at 5% = 10.00, split 3.33 / 6.67.
        $this->assertEqualsWithDelta(10.00, (float) $orders->sum('tax_amount'), 0.0001);
        $this->assertEqualsWithDelta(3.33, (float) $orders[0]->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(6.67, (float) $orders[1]->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(330.00, (float) $orders->sum('total_amount'), 0.0001);

        foreach ($orders as $order) {
            $lines = OrderItem::where('order_id', $order->id)->get();

            $this->assertGreaterThan(0, $lines->count());
            $this->assertEqualsWithDelta(0.05, (float) $order->tax_rate, 0.00005);
            $this->assertSame(
                (int) round(((float) $order->tax_amount) * 100),
                $this->centSum($lines),
                'SUM(order_items.tax_amount) must equal orders.tax_amount exactly.'
            );
            $this->assertSame(
                (int) round(((float) $order->subtotal - (float) $order->discount_amount) * 100),
                (int) round($lines->sum(fn ($line) => (float) $line->taxable_amount) * 100),
                'The lines taxable base must add up to subtotal - discount exactly.'
            );

            foreach ($lines as $line) {
                $this->assertEqualsWithDelta(0.05, (float) $line->tax_rate, 0.00005);
                $this->assertLessThanOrEqual((float) $line->subtotal, (float) $line->taxable_amount, 'A line is never taxed above its own price.');
            }
        }
    }

    #[Test]
    public function an_uneven_tax_split_puts_the_remainder_on_the_last_line(): void
    {
        $user = $this->customer();
        $cart = $this->cartFor($user);

        // No coupon: 5.00 of tax over 33.33 / 33.33 / 33.34. The exact share is 1.6665,
        // so the split must be 1.66 / 1.66 / 1.68 rather than 1.67 / 1.67 / 1.67.
        foreach ([['A', 'UNE-A', 33.33], ['B', 'UNE-B', 33.33], ['C', 'UNE-C', 33.34]] as [$name, $sku, $price]) {
            $product = $this->product($name, $sku, $price, 10);
            $cart->items()->create([
                'product_id'  => $product->id,
                'quantity'    => 1,
                'unit_price'  => $price,
                'total_price' => $price,
            ]);
        }

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout', $this->checkoutPayload())
            ->assertCreated();

        $order = Order::sole();
        $lines = OrderItem::where('order_id', $order->id)->orderBy('id')->get();

        $this->assertEqualsWithDelta(5.00, (float) $order->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(1.66, (float) $lines[0]->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(1.66, (float) $lines[1]->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(1.68, (float) $lines[2]->tax_amount, 0.0001, 'The remainder belongs to the last line.');
        $this->assertSame(500, $this->centSum($lines));
        $this->assertSame(500, (int) round(((float) $order->tax_amount) * 100));
    }

    private function customer(): User
    {
        return User::factory()->create([
            'status' => 'active',
            'phone'  => '01700000000',
        ]);
    }

    private function product(string $name, string $sku, float $price, int $stock, ?int $vendorId = null): Product
    {
        return Product::create([
            'vendor_id'      => $vendorId,
            'name'           => $name,
            'slug'           => strtolower($sku),
            'sku'            => $sku,
            'type'           => 'simple',
            'price'          => $price,
            'sale_price'     => null,
            'stock_quantity' => $stock,
            'manage_stock'   => true,
            'stock_status'   => 'in_stock',
            'status'         => 'active',
        ]);
    }

    private function cartFor(User $user, ?string $couponCode = null): Cart
    {
        if ($couponCode !== null) {
            $coupon = Coupon::create([
                'code'                 => $couponCode,
                'type'                 => 'fixed',
                'value'                => str_starts_with($couponCode, 'SPLIT') ? 100.00 : 10.00,
                'usage_limit'          => 10,
                'usage_limit_per_user' => 1,
                'used_count'           => 0,
                'is_active'            => true,
                'starts_at'            => null,
            ]);

            return Cart::create([
                'user_id'     => $user->id,
                'coupon_id'   => $coupon->id,
                'coupon_code' => $coupon->code,
            ]);
        }

        return Cart::create(['user_id' => $user->id]);
    }

    private function address(): array
    {
        return ['address_line1' => 'House 1', 'city' => 'Dhaka', 'country' => 'Bangladesh'];
    }

    private function checkoutPayload(): array
    {
        return [
            'shipping_address' => $this->address(),
            'payment_method'   => 'cod',
        ];
    }

    /** @param  \Illuminate\Support\Collection<int, OrderItem>  $lines */
    private function centSum($lines): int
    {
        return (int) round($lines->sum(fn ($line) => (float) $line->tax_amount) * 100);
    }
}
