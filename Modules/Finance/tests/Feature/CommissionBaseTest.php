<?php

namespace Modules\Finance\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Catalog\Models\Category;
use Modules\Finance\Models\Commission;
use Modules\Finance\Services\FinanceService;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * T6 — commission is charged on net merchandise (D3) and the rate resolves
 * product → category → vendor → platform default, frozen on the record.
 */
class CommissionBaseTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $vendor;
    private Category $category;
    private Product $product;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $vendorUser = User::factory()->create(['status' => 'active']);

        $this->vendor = Vendor::factory()->create([
            'user_id'         => $vendorUser->id,
            'status'          => 'active',
            'commission_rate' => 10.00,
            'commission_type' => 'percentage',
            'wallet_balance'  => 0,
            'total_earned'    => 0,
        ]);

        $this->category = Category::factory()->create(['commission_rate' => 0.00]);

        $this->product = Product::factory()->create([
            'vendor_id'   => $this->vendor->id,
            'category_id' => $this->category->id,
        ]);

        // subtotal 1000, discount 100, shipping 60, tax 45, fee 10 → total 1015
        $this->order = Order::create([
            'user_id'          => $vendorUser->id,
            'vendor_id'        => $this->vendor->id,
            'order_number'     => 'ORD-T6-TEST',
            'status'           => 'delivered',
            'delivered_at'     => now(),
            'payment_status'   => 'paid',
            'payment_method'   => 'cod',
            'subtotal'         => 1000.00,
            'discount_amount'  => 100.00,
            'coupon_discount'  => 100.00,
            'shipping_charge'  => 60.00,
            'tax_amount'       => 45.00,
            'tax_rate'         => 5.0000,
            'payment_fee'      => 10.00,
            'total_amount'     => 1015.00,
            'shipping_name'          => 'T6 Buyer',
            'shipping_phone'         => '01911000099',
            'shipping_address_line1' => 'House 9, Gulshan',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
        ]);

        OrderItem::create([
            'order_id'       => $this->order->id,
            'product_id'     => $this->product->id,
            'vendor_id'      => $this->vendor->id,
            'product_name'   => $this->product->name,
            'product_sku'    => $this->product->sku,
            'unit_price'     => 1000.00,
            'quantity'       => 1,
            'subtotal'       => 1000.00,
            'taxable_amount' => 900.00,
            'tax_amount'     => 45.00,
            'tax_rate'       => 5.0000,
        ]);
    }

    public function test_commission_base_excludes_tax_shipping_and_payment_fee(): void
    {
        $commission = app(FinanceService::class)->calculateCommission($this->order);

        $this->assertNotNull($commission);
        // 1000 subtotal − 100 discount = 900 net merchandise.
        $this->assertEquals(900.00, (float) $commission->commission_base);
        $this->assertEquals(90.00, (float) $commission->commission_amount);
        $this->assertEquals(10.00, (float) $commission->commission_rate);
        $this->assertEquals('vendor', $commission->commission_source);
        // Gross total is still kept for audit but is not the base.
        $this->assertEquals(1015.00, (float) $commission->order_total);
        $this->assertEquals(810.00, (float) $commission->net_earning);
    }

    public function test_category_rate_wins_over_vendor_rate(): void
    {
        $this->category->update(['commission_rate' => 15.00]);

        $commission = app(FinanceService::class)->calculateCommission($this->order);

        $this->assertEquals(15.00, (float) $commission->commission_rate);
        $this->assertEquals('category', $commission->commission_source);
        $this->assertEquals(135.00, (float) $commission->commission_amount);
        $this->assertEquals(765.00, (float) $commission->net_earning);
    }

    public function test_platform_default_is_used_when_vendor_and_category_rates_are_zero(): void
    {
        config(['ecommerce.vendor.default_commission_rate' => 12]);
        $this->vendor->update(['commission_rate' => 0]);

        $commission = app(FinanceService::class)->calculateCommission($this->order);

        $this->assertEquals(12.00, (float) $commission->commission_rate);
        $this->assertEquals('platform', $commission->commission_source);
        $this->assertEquals(108.00, (float) $commission->commission_amount);
    }

    public function test_approving_credits_only_net_merchandise(): void
    {
        $commission = app(FinanceService::class)->calculateCommission($this->order);
        app(FinanceService::class)->approveCommission($commission);

        // Wallet gets 900 − 90 = 810, not the 1015 order total minus commission.
        $this->assertEquals(810.00, (float) $this->vendor->fresh()->wallet_balance);
        $this->assertEquals(810.00, (float) $this->vendor->fresh()->total_earned);
        $this->assertEquals(810.00, (float) $commission->fresh()->net_earning);
    }

    public function test_partial_return_claws_back_commission_on_the_net_base(): void
    {
        $commission = app(FinanceService::class)->calculateCommission($this->order);
        app(FinanceService::class)->approveCommission($commission);
        $this->assertEquals(810.00, (float) $this->vendor->fresh()->wallet_balance);

        // Half of the merchandise is returned. The gross refund (472.50) includes
        // tax; the commission-relevant base refund is 450.00.
        app(FinanceService::class)->reverseCommissionForReturn(
            $this->order->fresh(),
            472.50,
            null,
            'partial return',
            450.00
        );

        $commission->refresh();
        // 90 commission × (450 / 900) = 45 clawed back.
        $this->assertEquals(45.00, (float) $commission->reversed_amount);
        // Vendor keeps 405: returned net base 450 minus the 45 commission share.
        $this->assertEquals(405.00, (float) $this->vendor->fresh()->wallet_balance);
    }

    public function test_successive_partial_returns_claw_back_in_proportion(): void
    {
        $commission = app(FinanceService::class)->calculateCommission($this->order);
        app(FinanceService::class)->approveCommission($commission);

        // First 300 of the 900 base: base and commission both shrink by a third.
        app(FinanceService::class)->reverseCommissionForReturn(
            $this->order->fresh(),
            300.00,
            null,
            'first partial',
            300.00
        );

        $commission->refresh();
        $this->assertEquals(600.00, (float) $commission->commission_base);
        $this->assertEquals(60.00, (float) $commission->commission_amount);
        $this->assertEquals(30.00, (float) $commission->reversed_amount);
        $this->assertEquals(540.00, (float) $commission->net_earning);
        $this->assertEquals(540.00, (float) $this->vendor->fresh()->wallet_balance);

        // The next 300 is half of the remaining base, so it claws back 30 again.
        app(FinanceService::class)->reverseCommissionForReturn(
            $this->order->fresh(),
            300.00,
            null,
            'second partial',
            300.00
        );

        $commission->refresh();
        $this->assertEquals(300.00, (float) $commission->commission_base);
        $this->assertEquals(30.00, (float) $commission->commission_amount);
        $this->assertEquals(60.00, (float) $commission->reversed_amount);
        $this->assertEquals(270.00, (float) $commission->net_earning);
        $this->assertEquals(270.00, (float) $this->vendor->fresh()->wallet_balance);
    }

    public function test_full_return_after_approval_cancels_commission_and_zeroes_wallet(): void
    {
        $commission = app(FinanceService::class)->calculateCommission($this->order);
        app(FinanceService::class)->approveCommission($commission);
        $this->assertEquals(810.00, (float) $this->vendor->fresh()->total_earned);

        app(FinanceService::class)->reverseCommissionForReturn(
            $this->order->fresh(),
            945.00,
            null,
            'full return',
            900.00
        );

        $commission->refresh();
        $this->assertEquals('cancelled', $commission->status);
        $this->assertEquals(0.00, (float) $commission->commission_base);
        $this->assertEquals(0.00, (float) $commission->commission_amount);
        $this->assertEquals(0.00, (float) $commission->net_earning);
        $this->assertEquals(90.00, (float) $commission->reversed_amount);

        $vendor = $this->vendor->fresh();
        $this->assertEquals(0.00, (float) $vendor->wallet_balance);
        $this->assertEquals(0.00, (float) $vendor->total_earned);
    }

    public function test_a_fixed_vendor_fee_is_charged_once_per_order(): void
    {
        $this->vendor->update([
            'commission_rate' => 50.00,
            'commission_type' => 'fixed',
        ]);

        $order = Order::create([
            'user_id'                => $this->vendor->user_id,
            'vendor_id'              => $this->vendor->id,
            'order_number'           => 'ORD-T6-FIXED',
            'status'                 => 'delivered',
            'delivered_at'           => now(),
            'payment_status'         => 'paid',
            'payment_method'         => 'cod',
            'subtotal'               => 1000.00,
            'discount_amount'        => 0.00,
            'shipping_charge'        => 0.00,
            'tax_amount'             => 0.00,
            'tax_rate'               => 0.0000,
            'total_amount'           => 1000.00,
            'shipping_name'          => 'T6 Buyer',
            'shipping_phone'         => '01911000099',
            'shipping_address_line1' => 'House 9, Gulshan',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
        ]);

        foreach ([500.00, 500.00] as $line) {
            OrderItem::create([
                'order_id'       => $order->id,
                'product_id'     => $this->product->id,
                'vendor_id'      => $this->vendor->id,
                'product_name'   => $this->product->name,
                'product_sku'    => $this->product->sku,
                'unit_price'     => $line,
                'quantity'       => 1,
                'subtotal'       => $line,
                'taxable_amount' => $line,
                'tax_amount'     => 0.00,
                'tax_rate'       => 0.0000,
            ]);
        }

        $commission = app(FinanceService::class)->calculateCommission($order);

        $this->assertEquals(1000.00, (float) $commission->commission_base);
        // A 50.00 flat fee is charged once, not once per line (which would be 100.00).
        $this->assertEquals(50.00, (float) $commission->commission_amount);
        $this->assertEquals(50.00, (float) $commission->commission_rate);
        $this->assertEquals('fixed', $commission->commission_type);
        $this->assertEquals(950.00, (float) $commission->net_earning);
    }
}
