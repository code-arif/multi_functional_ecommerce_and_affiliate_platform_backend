<?php

namespace Modules\Orders\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Finance\Models\Commission;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Orders\Models\ReturnRequest;
use Modules\Orders\Services\ReturnService;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorWalletTransaction;
use Tests\TestCase;

/**
 * T5 — refunds must follow the per-line tax snapshot (D5).
 *
 * Fixture: one order, two vendors' worth of lines collapsed to a single vendor.
 *   line A: 2 x 500 = 1000 gross, 900 net of discount, tax  45
 *   line B: 1 x 300 =  300 gross, 300 net of discount, tax  15
 *   order : subtotal 1300, discount 100, tax 60, shipping 60, total 1320
 */
class RefundTaxAwareTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private Vendor $vendor;
    private Order $order;
    private OrderItem $lineA;
    private OrderItem $lineB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::factory()->create(['status' => 'active']);

        $this->vendor = Vendor::factory()->create([
            'status'          => 'active',
            'commission_rate' => 10.00,
            'commission_type' => 'percentage',
            'wallet_balance'  => 0,
            'total_earned'    => 0,
        ]);

        $this->order = Order::create([
            'user_id'                => $this->customer->id,
            'vendor_id'              => $this->vendor->id,
            'status'                 => 'delivered',
            'delivered_at'           => now(),
            'payment_method'         => 'cod',
            'payment_status'         => 'paid',
            'subtotal'               => 1300.00,
            'discount_amount'        => 100.00,
            'coupon_discount'        => 100.00,
            'tax_amount'             => 60.00,
            'tax_rate'               => 5.0000,
            'shipping_charge'        => 60.00,
            'total_amount'           => 1320.00,
            'shipping_name'          => 'Tariq Buyer',
            'shipping_phone'         => '01911000003',
            'shipping_address_line1' => 'House 5, Gulshan',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
        ]);

        $this->lineA = OrderItem::create([
            'order_id'       => $this->order->id,
            'product_name'   => 'Headphone Pro',
            'product_sku'    => 'HP-100',
            'unit_price'     => 500.00,
            'quantity'       => 2,
            'subtotal'       => 1000.00,
            'tax_rate'       => 5.0000,
            'taxable_amount' => 900.00,
            'tax_amount'     => 45.00,
        ]);

        $this->lineB = OrderItem::create([
            'order_id'       => $this->order->id,
            'product_name'   => 'Charging Dock',
            'product_sku'    => 'CD-200',
            'unit_price'     => 300.00,
            'quantity'       => 1,
            'subtotal'       => 300.00,
            'tax_rate'       => 5.0000,
            'taxable_amount' => 300.00,
            'tax_amount'     => 15.00,
        ]);
    }

    public function test_full_return_refunds_merchandise_tax_and_shipping(): void
    {
        $rma = $this->submit([
            ['order_item_uuid' => $this->lineA->uuid, 'quantity' => 2],
            ['order_item_uuid' => $this->lineB->uuid, 'quantity' => 1],
        ]);

        // 945 (line A incl. tax) + 315 (line B incl. tax) + 60 shipping = 1320 paid.
        $this->assertEquals(1320.00, (float) $rma->refund_amount);

        $itemA = $rma->items()->where('order_item_id', $this->lineA->id)->first();
        $itemB = $rma->items()->where('order_item_id', $this->lineB->id)->first();

        // 900 + 45 spread over two units, tax included.
        $this->assertEquals(472.50, (float) $itemA->unit_refund_amount);
        $this->assertEquals(315.00, (float) $itemB->unit_refund_amount);
    }

    public function test_partial_return_refunds_proportional_tax_without_shipping(): void
    {
        // Return one of the two units on line A: half of 900 net + 22.50 tax.
        $rma = $this->submit([
            ['order_item_uuid' => $this->lineA->uuid, 'quantity' => 1],
        ]);

        $this->assertEquals(472.50, (float) $rma->refund_amount);
        $this->assertLessThan((float) $this->order->total_amount, (float) $rma->refund_amount);
    }

    public function test_refund_is_capped_at_the_amount_actually_paid(): void
    {
        Payment::create([
            'order_id'       => $this->order->id,
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'gateway'        => 'cod',
            'status'         => 'completed',
            'transaction_id' => 'COD-CAPTURED-1000',
            'amount'         => 1000.00,
            'fee'            => 0,
            'net'            => 1000.00,
            'currency'       => 'BDT',
            'paid_at'        => now(),
        ]);

        $rma = $this->submit([
            ['order_item_uuid' => $this->lineA->uuid, 'quantity' => 2],
            ['order_item_uuid' => $this->lineB->uuid, 'quantity' => 1],
        ]);

        $this->assertEquals(1000.00, (float) $rma->refund_amount);
    }

    public function test_completing_a_full_return_refunds_paid_amount_and_reverses_commission(): void
    {
        // Commission was charged on the 1200 net merchandise base at 10% and
        // approved into the wallet as 1080 (1200 - 120).
        $commission = Commission::create([
            'order_id'          => $this->order->id,
            'vendor_id'         => $this->vendor->id,
            'order_total'       => 1320.00,
            'commission_base'   => 1200.00,
            'commission_rate'   => 10.00,
            'commission_type'   => 'percentage',
            'commission_source' => 'vendor',
            'commission_amount' => 120.00,
            'net_earning'       => 1080.00,
            'reversed_amount'   => 0,
            'status'            => 'approved',
            'approved_at'       => now(),
        ]);

        $this->vendor->update(['wallet_balance' => 1080.00]);

        $rma = $this->submit([
            ['order_item_uuid' => $this->lineA->uuid, 'quantity' => 2],
            ['order_item_uuid' => $this->lineB->uuid, 'quantity' => 1],
        ]);

        $rma->items()->update(['qc_outcome' => 'restockable', 'restocked_quantity' => 1]);
        $rma->update(['status' => ReturnRequest::STATUS_QC_PASSED]);

        app(ReturnService::class)->completeRefundForReturn($rma->fresh());

        $refund = Refund::where('order_id', $this->order->id)->firstOrFail();
        $this->assertEquals(1320.00, (float) $refund->amount);
        $this->assertEquals('completed', $refund->status);

        $commission->refresh();
        $this->assertEquals(120.00, (float) $commission->reversed_amount);

        $this->assertEquals(0.00, (float) $this->vendor->fresh()->wallet_balance);
        $this->assertTrue(
            VendorWalletTransaction::where('vendor_id', $this->vendor->id)
                ->where('type', 'refund')
                ->exists()
        );

        $this->assertEquals('refunded', $this->order->fresh()->payment_status);
    }

    private function submit(array $items): ReturnRequest
    {
        return app(ReturnService::class)->submitReturnRequest($this->order, $this->customer, [
            'reason_code'     => 'Changed mind',
            'resolution_type' => 'refund',
            'items'           => $items,
        ]);
    }
}
