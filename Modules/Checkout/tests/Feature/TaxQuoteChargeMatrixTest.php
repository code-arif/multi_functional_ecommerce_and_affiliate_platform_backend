<?php

namespace Modules\Checkout\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Cart\Models\Cart;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Product\Models\Product;
use Modules\Promotions\Models\Coupon;
use Modules\Vendor\Models\Vendor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * T4 / D1: one quote path on the post-discount base.
 *
 * `POST /checkout/preview`, `POST /checkout/calculate-tax` and order creation must all
 * agree, and the tax must be computed on what the customer actually pays for the goods
 * (subtotal − coupon), not on the pre-discount subtotal the old code used.
 *
 * Each basket states the numbers explicitly, so a wrong base shows up as a wrong figure
 * rather than only as a broken invariant. Every basket also asserts the invariants, which
 * is what keeps multi-line/multi-vendor baskets honest.
 */
class TaxQuoteChargeMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function baskets(): array
    {
        return [
            'no coupon, quantity 2' => [[
                'lines'    => [['price' => 100.00, 'qty' => 2]],
                'coupon'   => null,
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 200.00, 'discount' => 0.00, 'tax' => 10.00, 'grand' => 270.00],
            ]],
            'fixed 10.00 off 200.00' => [[
                'lines'    => [['price' => 200.00, 'qty' => 1]],
                'coupon'   => ['type' => 'fixed', 'value' => 10.00],
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 200.00, 'discount' => 10.00, 'tax' => 9.50, 'grand' => 259.50],
            ]],
            '10% off 1000.00, free shipping threshold reached' => [[
                'lines'    => [['price' => 1000.00, 'qty' => 1]],
                'coupon'   => ['type' => 'percentage', 'value' => 10.00],
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 1000.00, 'discount' => 100.00, 'tax' => 45.00, 'grand' => 945.00],
            ]],
            '10% capped at 25.00' => [[
                'lines'    => [['price' => 1000.00, 'qty' => 1]],
                'coupon'   => ['type' => 'percentage', 'value' => 10.00, 'max' => 25.00],
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 1000.00, 'discount' => 25.00, 'tax' => 48.75, 'grand' => 1023.75],
            ]],
            '100% coupon: no tax on free merchandise' => [[
                'lines'    => [['price' => 500.00, 'qty' => 1]],
                'coupon'   => ['type' => 'percentage', 'value' => 100.00],
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 500.00, 'discount' => 500.00, 'tax' => 0.00, 'grand' => 60.00],
            ]],
            'fixed discount larger than the basket is capped at the subtotal' => [[
                'lines'    => [['price' => 50.00, 'qty' => 1]],
                'coupon'   => ['type' => 'fixed', 'value' => 100.00],
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 50.00, 'discount' => 50.00, 'tax' => 0.00, 'grand' => 60.00],
            ]],
            'three fractional lines with a 10.00 coupon' => [[
                'lines'    => [
                    ['price' => 33.33, 'qty' => 1],
                    ['price' => 33.33, 'qty' => 1],
                    ['price' => 33.34, 'qty' => 1],
                ],
                'coupon'   => ['type' => 'fixed', 'value' => 10.00],
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 100.00, 'discount' => 10.00, 'tax' => 4.50, 'grand' => 154.50],
            ]],
            'zero-rated destination' => [[
                'lines'    => [['price' => 250.00, 'qty' => 1]],
                'coupon'   => ['type' => 'fixed', 'value' => 50.00],
                'country'  => 'USA',
                'expected' => ['subtotal' => 250.00, 'discount' => 50.00, 'tax' => 0.00, 'grand' => 260.00],
            ]],
            'two vendors split the coupon and the tax' => [[
                'lines'    => [
                    ['price' => 100.00, 'qty' => 1, 'vendor' => 1],
                    ['price' => 200.00, 'qty' => 1, 'vendor' => 2],
                ],
                'coupon'   => ['type' => 'fixed', 'value' => 100.00],
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 300.00, 'discount' => 100.00, 'tax' => 10.00, 'grand' => 330.00],
            ]],
            'half of a 1999.00 basket' => [[
                'lines'    => [['price' => 1999.00, 'qty' => 1]],
                'coupon'   => ['type' => 'percentage', 'value' => 50.00],
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 1999.00, 'discount' => 999.50, 'tax' => 49.98, 'grand' => 1049.48],
            ]],
            'awkward unit price, quantity 7' => [[
                'lines'    => [['price' => 19.99, 'qty' => 7]],
                'coupon'   => null,
                'country'  => 'Bangladesh',
                'expected' => ['subtotal' => 139.93, 'discount' => 0.00, 'tax' => 7.00, 'grand' => 206.93],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $basket
     */
    #[Test]
    #[DataProvider('baskets')]
    public function quote_equals_charge_on_the_post_discount_base(array $basket): void
    {
        $user = User::factory()->create(['status' => 'active', 'phone' => '01700000000']);
        $cart = $this->cartWith($user, $basket);
        $address = ['address_line1' => 'House 1', 'city' => 'Dhaka', 'country' => $basket['country']];
        $payload = ['shipping_address' => $address, 'payment_method' => 'cod'];

        $preview = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout/preview', $payload)
            ->assertOk()
            ->json('data');

        $quote = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout/calculate-tax', ['country' => $basket['country']])
            ->assertOk()
            ->json('data');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/checkout', $payload)
            ->assertCreated();

        $orders = Order::orderBy('id')->get();
        $expected = $basket['expected'];

        // The three paths agree, and they agree with the stated arithmetic.
        $this->assertEqualsWithDelta($expected['subtotal'], (float) $preview['subtotal'], 0.01, 'Preview subtotal.');
        $this->assertEqualsWithDelta($expected['discount'], (float) $preview['discount_total'], 0.01, 'Preview discount.');
        $this->assertEqualsWithDelta($expected['tax'], (float) $preview['tax_total'], 0.01, 'Preview tax.');
        $this->assertEqualsWithDelta($expected['grand'], (float) $preview['grand_total'], 0.01, 'Preview grand total.');

        $this->assertEqualsWithDelta($expected['tax'], (float) $quote['tax_amount'], 0.01, 'Calculate-tax must quote the same tax.');
        $this->assertEqualsWithDelta(
            round($expected['subtotal'] - $expected['discount'], 2),
            (float) $quote['taxable_amount'],
            0.01,
            'Calculate-tax must quote the post-discount base.'
        );

        $this->assertEqualsWithDelta($expected['subtotal'], (float) $orders->sum('subtotal'), 0.01, 'Charged subtotal.');
        $this->assertEqualsWithDelta($expected['discount'], (float) $orders->sum('discount_amount'), 0.01, 'Charged discount.');
        $this->assertEqualsWithDelta($expected['tax'], (float) $orders->sum('tax_amount'), 0.01, 'Charged tax.');
        $this->assertEqualsWithDelta($expected['grand'], (float) $orders->sum('total_amount'), 0.01, 'Charged grand total.');

        foreach ($orders as $order) {
            $lines = OrderItem::where('order_id', $order->id)->get();

            $this->assertGreaterThan(0, $lines->count());
            $this->assertEqualsWithDelta(
                (float) $order->tax_amount,
                round((float) $order->subtotal - (float) $order->discount_amount, 2) * (float) $order->tax_rate,
                0.01,
                'The order tax must be the post-discount base times the recorded rate.'
            );
            $this->assertSame(
                (int) round(((float) $order->tax_amount) * 100),
                (int) round($lines->sum(fn ($line) => (float) $line->tax_amount) * 100),
                'SUM(order_items.tax_amount) must equal orders.tax_amount exactly.'
            );
            $this->assertSame(
                (int) round((((float) $order->subtotal) - ((float) $order->discount_amount)) * 100),
                (int) round($lines->sum(fn ($line) => (float) $line->taxable_amount) * 100),
                'SUM(order_items.taxable_amount) must equal subtotal - discount exactly.'
            );

            foreach ($lines as $line) {
                $this->assertLessThanOrEqual(
                    (float) $line->subtotal + 0.001,
                    (float) $line->taxable_amount,
                    'A line can never be taxed above its own price.'
                );
                $this->assertGreaterThanOrEqual(0.0, (float) $line->taxable_amount);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $basket
     */
    private function cartWith(User $user, array $basket): Cart
    {
        $coupon = null;

        if ($basket['coupon'] !== null) {
            $spec = $basket['coupon'];
            $coupon = Coupon::create([
                'code'                 => 'BASKET-' . strtoupper(substr(md5(json_encode($spec)), 0, 8)),
                'type'                 => $spec['type'],
                'value'                => $spec['value'],
                'maximum_discount'     => $spec['max'] ?? null,
                'usage_limit'          => 10,
                'usage_limit_per_user' => 1,
                'used_count'           => 0,
                'is_active'            => true,
                'starts_at'            => null,
            ]);
        }

        $cart = Cart::create([
            'user_id'     => $user->id,
            'coupon_id'   => $coupon?->id,
            'coupon_code' => $coupon?->code,
        ]);

        $vendors = [];

        foreach ($basket['lines'] as $index => $line) {
            $vendorId = null;

            if (! empty($line['vendor'])) {
                $vendorId = $vendors[$line['vendor']] ??= Vendor::create([
                    'user_id'   => User::factory()->create(['status' => 'active'])->id,
                    'shop_name' => 'Basket Shop ' . $line['vendor'],
                    'slug'      => 'basket-shop-' . $line['vendor'],
                    'status'    => 'active',
                ])->id;
            }

            $product = Product::create([
                'vendor_id'      => $vendorId,
                'name'           => 'Basket Line ' . $index,
                'slug'           => 'basket-line-' . $index,
                'sku'            => 'BASKET-' . $index,
                'type'           => 'simple',
                'price'          => $line['price'],
                'sale_price'     => null,
                'stock_quantity' => 100,
                'manage_stock'   => true,
                'stock_status'   => 'in_stock',
                'status'         => 'active',
            ]);

            $cart->items()->create([
                'product_id'  => $product->id,
                'quantity'    => $line['qty'],
                'unit_price'  => $line['price'],
                'total_price' => round($line['price'] * $line['qty'], 2),
            ]);
        }

        return $cart;
    }
}
