<?php

namespace Modules\Payments\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * P1 T13 — a manual refund must say how the money left.
 *
 * COD and bank-transfer refunds have no provider to return an id, and the admin
 * endpoint used to push them at a gateway that refuses to refund COD, leaving a
 * `failed` refund row behind. The money is paid out by hand, so the refund is
 * recorded as completed together with the payout method and reference.
 */
class CodRefundDisbursementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Order $order;
    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['payments.view', 'payments.refund'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $customer = User::factory()->create(['status' => 'active']);

        $this->order = Order::create([
            'order_number'     => 'ORD-COD-REFUND',
            'user_id'          => $customer->id,
            'subtotal'         => 1000.00,
            'shipping_charge'  => 60.00,
            'tax_amount'       => 50.00,
            'total_amount'     => 1110.00,
            'status'           => OrderStatus::Delivered->value,
            'payment_method'   => 'cod',
            'payment_status'   => 'paid',
            'paid_at'          => now()->subDay(),
            'tracking_token'   => 'tok-cod-refund',
            'shipping_name'    => 'COD Buyer',
            'shipping_phone'   => '01911000777',
            'shipping_address_line1' => 'House 7, Dhanmondi',
            'shipping_city'    => 'Dhaka',
            'shipping_country' => 'Bangladesh',
        ]);

        $this->payment = Payment::create([
            'order_id'       => $this->order->id,
            'payment_method' => 'cod',
            'gateway'        => 'cod',
            'payment_status' => 'paid',
            'status'         => 'completed',
            'transaction_id' => 'COD-TXN-1',
            'amount'         => 1110.00,
            'fee'            => 0,
            'net'            => 1110.00,
            'currency'       => 'BDT',
            'paid_at'        => now()->subDay(),
        ]);
    }

    public function test_a_cod_refund_records_the_payout_reference_and_completes(): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/payments/{$this->payment->uuid}/refund", [
                'amount'                 => 300.00,
                'reason'                 => 'Damaged item',
                'disbursement_method'    => 'bank',
                'disbursement_reference' => 'BRAC-TRF-99812',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.disbursement_method', 'bank')
            ->assertJsonPath('data.disbursement_reference', 'BRAC-TRF-99812');

        $refund = Refund::where('payment_id', $this->payment->id)->firstOrFail();
        $this->assertSame('completed', $refund->status);
        $this->assertSame('bank', $refund->disbursement_method);
        $this->assertSame('BRAC-TRF-99812', $refund->disbursement_reference);
        $this->assertNotNull($refund->processed_at);

        $this->assertSame('partially_refunded', $this->payment->fresh()->payment_status);
    }

    public function test_a_full_cod_refund_marks_payment_and_order_refunded(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/payments/{$this->payment->uuid}/refund", [
                'amount'              => 1110.00,
                'reason'              => 'Returned to courier',
                'disbursement_method' => 'cash',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $refund = Refund::where('payment_id', $this->payment->id)->firstOrFail();
        $this->assertSame('cash', $refund->disbursement_method);
        $this->assertNull($refund->disbursement_reference);

        $this->assertSame('refunded', $this->payment->fresh()->payment_status);
        $this->assertSame('refunded', $this->order->fresh()->payment_status);
    }

    public function test_a_refund_cannot_exceed_the_amount_paid(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/payments/{$this->payment->uuid}/refund", [
                'amount' => 1200.00,
            ])
            ->assertStatus(422);

        $this->assertSame(0, Refund::where('payment_id', $this->payment->id)->count());
    }
}
