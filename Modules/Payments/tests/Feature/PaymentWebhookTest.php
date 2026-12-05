<?php

namespace Modules\Payments\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Models\PaymentWebhookEvent;
use Modules\Payments\Models\Transaction;
use Tests\TestCase;

/**
 * T8 — provider callbacks must be verified, persisted once and applied once.
 */
class PaymentWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Payment $payment;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        PaymentGateway::seedDefaults();
        // Model update (not a query-builder update) so the encrypted:array cast
        // actually encrypts the credentials the driver reads back.
        PaymentGateway::where('code', 'sslcommerz')->firstOrFail()->update([
            'is_active'   => true,
            'mode'        => 'sandbox',
            'credentials' => ['store_id' => 'testbox', 'store_password' => 'qwerty'],
        ]);

        $this->order = Order::create([
            'order_number'   => 'ORD-WH-1001',
            'subtotal'       => 900.00,
            'tax_amount'     => 45.00,
            'shipping_charge' => 0,
            'total_amount'   => 945.00,
            'status'         => 'pending',
            'payment_method' => 'sslcommerz',
            'payment_status' => 'pending',
            'tracking_token' => 'tok-wh-1001',
            'shipping_name'          => 'Tariq Buyer',
            'shipping_phone'         => '01911000003',
            'shipping_address_line1' => 'House 5, Gulshan',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
        ]);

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
            'gateway_response' => ['redirect_url' => 'https://sandbox.sslcommerz.com/EasyCheckOut/test'],
        ]);
    }

    public function test_verified_webhook_marks_payment_and_order_paid(): void
    {
        $this->fakeValidation();

        $this->postJson('/api/v1/payments/webhook/sslcommerz', $this->paidPayload())
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'processed');

        $this->payment->refresh();
        $this->assertSame('paid', $this->payment->payment_status);
        $this->assertSame('BANK-1001', $this->payment->transaction_id);
        $this->assertNotNull($this->payment->paid_at);
        $this->assertSame('VAL-1001', $this->payment->gateway_response['val_id']);

        $this->order->refresh();
        $this->assertSame('paid', $this->order->payment_status);
        $this->assertNotNull($this->order->paid_at);

        $event = PaymentWebhookEvent::firstOrFail();
        $this->assertSame('sslcommerz', $event->provider);
        $this->assertSame('VAL-1001', $event->event_id);
        $this->assertSame(PaymentWebhookEvent::STATUS_PROCESSED, $event->status);
        $this->assertTrue($event->signature_valid);
        $this->assertSame($this->payment->id, $event->payment_id);
        $this->assertSame($this->order->id, $event->order_id);
        $this->assertNotNull($event->processed_at);

        $this->assertDatabaseHas('transactions', [
            'payment_id'     => $this->payment->id,
            'type'           => 'payment',
            'status'         => 'completed',
            'transaction_id' => 'BANK-1001',
        ]);
    }

    public function test_replayed_webhook_is_recorded_as_duplicate_and_changes_nothing(): void
    {
        $this->fakeValidation();

        $this->postJson('/api/v1/payments/webhook/sslcommerz', $this->paidPayload())->assertOk();
        $paidAt = $this->payment->fresh()->paid_at;

        $this->postJson('/api/v1/payments/webhook/sslcommerz', $this->paidPayload())
            ->assertOk()
            ->assertJsonPath('data.status', 'duplicate');

        $this->assertSame(1, PaymentWebhookEvent::count());
        $this->assertSame(1, Transaction::where('type', 'payment')->count());
        $this->assertSame(
            PaymentWebhookEvent::STATUS_PROCESSED,
            PaymentWebhookEvent::firstOrFail()->status
        );
        $this->assertEquals($paidAt, $this->payment->fresh()->paid_at);
    }

    public function test_forged_signature_is_rejected_without_touching_state(): void
    {
        $this->postJson('/api/v1/payments/webhook/sslcommerz', $this->paidPayload([
            'verify_sign' => 'DEADBEEFDEADBEEFDEADBEEFDEADBEEF',
        ]))->assertStatus(400)
            ->assertJsonPath('success', false);

        $this->assertSame(0, PaymentWebhookEvent::count());
        $this->assertSame('pending', $this->payment->fresh()->payment_status);
    }

    public function test_amount_mismatch_is_recorded_as_disputed_and_payment_stays_pending(): void
    {
        $this->fakeValidation(['amount' => '500.00']);

        $this->postJson('/api/v1/payments/webhook/sslcommerz', $this->paidPayload(['amount' => '500.00']))
            ->assertOk()
            ->assertJsonPath('data.status', 'disputed');

        $this->assertSame('pending', $this->payment->fresh()->payment_status);

        $event = PaymentWebhookEvent::firstOrFail();
        $this->assertSame(PaymentWebhookEvent::STATUS_DISPUTED, $event->status);
        $this->assertNotNull($event->error);
    }

    public function test_unknown_reference_is_acknowledged_and_recorded_as_failed(): void
    {
        $this->fakeValidation(['tran_id' => 'ghost-payment-uuid']);

        $this->postJson('/api/v1/payments/webhook/sslcommerz', $this->paidPayload([
            'tran_id' => 'ghost-payment-uuid',
            'val_id'  => 'VAL-GHOST',
        ]))->assertOk()
            ->assertJsonPath('data.status', 'failed');

        $event = PaymentWebhookEvent::firstOrFail();
        $this->assertSame(PaymentWebhookEvent::STATUS_FAILED, $event->status);
        $this->assertSame('Unknown payment reference.', $event->error);
        $this->assertSame('pending', $this->payment->fresh()->payment_status);
    }

    public function test_unknown_provider_returns_404(): void
    {
        $this->postJson('/api/v1/payments/webhook/paypal', [])
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_hosted_return_settles_payment_and_redirects_to_storefront(): void
    {
        $this->fakeValidation();

        $this->post('/api/v1/payments/return/success', $this->paidPayload())
            ->assertRedirectContains('/checkout/return?status=success');

        $this->assertSame('paid', $this->payment->fresh()->payment_status);
        $this->assertSame(1, PaymentWebhookEvent::count());
    }

    public function test_unverified_cancel_return_does_not_change_payment(): void
    {
        $this->post('/api/v1/payments/return/cancel', [
            'tran_id' => $this->payment->uuid,
            'status'  => 'CANCELLED',
        ])->assertRedirectContains('/checkout/return?status=cancel');

        $this->assertSame('pending', $this->payment->fresh()->payment_status);
        $this->assertSame(0, PaymentWebhookEvent::count());
    }

    public function test_signature_matches_the_documented_verify_key_subset_hash(): void
    {
        $this->fakeValidation();

        $payload = $this->paidPayload([
            'store_id'      => 'testbox',
            'card_type'     => 'VISA-Dutch Bangla',
            'bank_tran_id'  => 'BANK-1001',
            'tran_date'     => '2026-12-05 10:06:11',
            'risk_level'    => '0',
            'card_no'       => '411111XXXXXX1111',
            'currency_type' => 'BDT',
        ]);

        // Real callbacks list the covered fields in verify_key; the digest is
        // built from that subset only, never the whole payload.
        $payload['verify_key'] = 'amount,bank_tran_id,card_type,currency,status,store_id,tran_date,tran_id,val_id';
        $payload['verify_sign'] = $this->signIpn($payload);

        $this->postJson('/api/v1/payments/webhook/sslcommerz', $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'processed');

        $this->assertTrue(PaymentWebhookEvent::firstOrFail()->signature_valid);
        $this->assertSame('paid', $this->payment->fresh()->payment_status);

        // The same payload digested over every field (the old local scheme) is
        // not what SSLCommerz sends and must not verify.
        $this->assertNotSame($this->signIpn($payload), $this->signIpn($payload, whole: true));
    }

    private function signIpn(array $payload, bool $whole = false): string
    {
        $keys = $whole
            ? array_keys(array_diff_key($payload, ['verify_sign' => true, 'verify_key' => true]))
            : array_filter(array_map('trim', explode(',', (string) $payload['verify_key'])));

        $data = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                $data[$key] = $payload[$key];
            }
        }

        $data['store_passwd'] = md5('qwerty');
        ksort($data);

        return strtoupper(md5(implode('&', array_map(
            fn ($key) => $key . '=' . $data[$key],
            array_keys($data),
        ))));
    }

    private function fakeValidation(array $overrides = []): void
    {
        Http::fake([
            'sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => Http::response(array_merge([
                'status'        => 'VALID',
                'tran_id'       => $this->payment->uuid,
                'val_id'        => 'VAL-1001',
                'bank_tran_id'  => 'BANK-1001',
                'amount'        => '945.00',
                'currency'      => 'BDT',
            ], $overrides), 200),
        ]);
    }

    private function paidPayload(array $overrides = []): array
    {
        return array_merge([
            'tran_id'  => $this->payment->uuid,
            'val_id'   => 'VAL-1001',
            'status'   => 'VALID',
            'amount'   => '945.00',
            'currency' => 'BDT',
        ], $overrides);
    }
}
