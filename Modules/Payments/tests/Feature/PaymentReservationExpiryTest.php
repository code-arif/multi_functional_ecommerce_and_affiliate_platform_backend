<?php

namespace Modules\Payments\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use App\Models\User;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Services\WebhookResult;
use Modules\Payments\Services\PaymentService;
use Tests\TestCase;

    /**
     * T11 — reservation expiry gate for pending online payment attempts.
     *
     * A payment attempt that is neither confirmed nor failed is a reservation:
     * it holds the order in limbo and, for hosted gateways, the provider session
     * should not be treated as good indefinitely. Once the attempt has expired,
     * the payment must stop moving to paid and the order is reusable.
     *
     * This gate is a money-path guard on pending online payments; it does not
     * touch COD, manual or already settled paths.
     */
class PaymentReservationExpiryTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGateway $gateway;
    private Order $order;
    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        // The hosted driver must never reach the provider from a test.
        Http::fake([
            'sandbox.sslcommerz.com/gwprocess/v4/api.php*' => Http::response([
                'status'         => 'SUCCESS',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/EasyCheckOut/qa-session',
            ], 200),
        ]);

        $this->seed(\Modules\RBAC\Database\Seeders\RBACSeeder::class);

        PaymentGateway::seedDefaults();

        $this->gateway = PaymentGateway::where('code', 'sslcommerz')->firstOrFail();
        $this->gateway->update([
            'is_active'        => true,
            'mode'             => 'sandbox',
            'driver'           => 'sslcommerz',
            'requires_online_action' => true,
            'credentials'      => [
                'store_id'       => 'testbox',
                'store_password' => 'qwerty',
                'test_secret'    => 'expiry-test-secret',
            ],
        ]);

        $this->customer = User::create([
            'name'     => 'Expiry Test Buyer',
            'email'    => 'expiry-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'status'   => 'active',
        ]);
        $this->customer->assignRole('customer');

        $this->order = Order::create([
            'order_number'   => 'ORD-EXP-1001',
            'user_id'        => $this->customer->id,
            'subtotal'       => 900.00,
            'tax_amount'     => 45.00,
            'shipping_charge'=> 0,
            'total_amount'   => 945.00,
            'status'         => OrderStatus::Pending->value,
            'payment_method' => 'sslcommerz',
            'payment_status' => 'pending',
            'tracking_token' => 'tok-exp-1001',
            'shipping_name'  => 'Expiry Test Buyer',
            'shipping_phone' => '01911000009',
            'shipping_address_line1' => 'House 9, Gulshan',
            'shipping_city'  => 'Dhaka',
            'shipping_country' => 'Bangladesh',
        ]);

        $this->order->refresh();
        $this->assertGreaterThan(0, $this->order->id);

        $this->payment = Payment::create([
            'order_id'         => $this->order->id,
            'payment_method'   => 'sslcommerz',
            'payment_status'   => 'pending',
            'gateway'          => 'sslcommerz',
            'status'           => 'pending',
            'amount'           => 945.00,
            'fee'              => 0,
            'net'              => 945.00,
            'currency'         => 'BDT',
            'expires_at'       => now()->subMinute(),
            'paid_at'          => null,
            'transaction_id'   => 'TXN-EXP-1001',
        ]);
    }

    public function test_expired_pending_payment_is_not_settled_by_a_webhook(): void
    {
        $this->assertNotNull($this->payment->expires_at);
        $this->assertTrue($this->payment->expires_at->isPast());

        $paymentService = app(PaymentService::class);

        $result = new WebhookResult(
            valid: true,
            eventId: 'VAL-EXP-1001',
            eventType: 'payment_status',
            outcome: 'paid',
            transactionId: (string) $this->payment->uuid,
            reference: (string) $this->payment->uuid,
            amount: 945.00,
            currency: 'BDT',
            message: 'VALID',
            raw: [
                'val_id'       => 'VAL-EXP-1001',
                'bank_tran_id' => 'BANK-EXP-1001',
            ],
        );

        $response = $paymentService->handleGatewayCallback($result);

        $this->assertSame('pending', $this->payment->fresh()->payment_status);
        $this->assertNull($this->payment->fresh()->paid_at);

        $this->assertSame('ignored', $response['status']);
        $this->assertInstanceOf(Payment::class, $response['payment']);
        $this->assertSame('Payment attempt has expired.', $response['error']);
    }

    public function test_expired_pending_payment_can_be_re_initiated_for_an_unpaid_order(): void
    {
        $order = $this->order->fresh();

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame(OrderStatus::Pending->value, $order->status);

        $response = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/process', [
                'order_uuid'     => $order->uuid,
                'payment_method' => 'sslcommerz',
            ]);

        $response->assertCreated()->assertJsonPath('success', true);

        $payment = Payment::where('order_id', $order->id)->latest('id')->firstOrFail();

        // A fresh reservation replaces the dead one instead of reusing its session.
        $this->assertNotSame($this->payment->id, $payment->id);
        $this->assertSame('pending', $payment->payment_status);
        $this->assertNotNull($payment->expires_at);
        $this->assertTrue($payment->expires_at->isFuture());

        // The abandoned attempt is kept for the audit trail, not deleted.
        $dead = $this->payment->fresh();
        $this->assertSame('expired', $dead->status);
        $this->assertSame('expired', $dead->payment_status);
    }

    public function test_expired_pending_payment_cannot_mark_a_paid_order_paid_again(): void
    {
        $this->order->update([
            'payment_status' => 'paid',
            'paid_at'        => now(),
        ]);

        $response = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/process', [
                'order_uuid'     => $this->order->uuid,
                'payment_method' => 'sslcommerz',
            ]);

        $response->assertStatus(400)->assertJsonPath('success', false);

        $newPayment = Payment::where('order_id', $this->order->id)
            ->where('id', '!=', $this->payment->id)
            ->exists();

        $this->assertFalse($newPayment);
    }
}
