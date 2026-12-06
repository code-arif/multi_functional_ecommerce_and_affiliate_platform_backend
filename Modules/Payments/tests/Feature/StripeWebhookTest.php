<?php

namespace Modules\Payments\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Models\PaymentWebhookEvent;
use Tests\TestCase;

/**
 * P1 T14 — Stripe callbacks are only believed when they are signed.
 *
 * Stripe posts to `/api/v1/payments/webhook/stripe`. Before this gate the
 * provider had no verifier at all (the endpoint answered 404), so a card payment
 * could never settle by webhook. Now the `Stripe-Signature` header is checked
 * against the endpoint secret over the exact raw body, inside a replay window,
 * and nothing mutates money state until it verifies.
 */
class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_9f2b';

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        PaymentGateway::seedDefaults();

        PaymentGateway::where('code', 'stripe')->firstOrFail()->update([
            'is_active'   => true,
            'mode'        => 'sandbox',
            'credentials' => ['webhook_secret' => self::SECRET, 'secret_key' => 'sk_test_x'],
        ]);

        $customer = User::factory()->create(['status' => 'active']);

        $order = Order::create([
            'order_number'     => 'ORD-STRIPE-1',
            'user_id'          => $customer->id,
            'subtotal'         => 500.00,
            'shipping_charge'  => 0,
            'tax_amount'       => 0,
            'total_amount'     => 500.00,
            'status'           => OrderStatus::Pending->value,
            'payment_method'   => 'stripe',
            'payment_status'   => 'pending',
            'tracking_token'   => 'tok-stripe-1',
            'shipping_name'    => 'Card Buyer',
            'shipping_phone'   => '01911000666',
            'shipping_address_line1' => 'House 6, Banani',
            'shipping_city'    => 'Dhaka',
            'shipping_country' => 'Bangladesh',
        ]);

        $this->payment = Payment::create([
            'order_id'       => $order->id,
            'payment_method' => 'stripe',
            'gateway'        => 'stripe',
            'payment_status' => 'pending',
            'status'         => 'pending',
            'transaction_id' => 'pi_test_1',
            'amount'         => 500.00,
            'fee'            => 0,
            'net'            => 500.00,
            'currency'       => 'BDT',
        ]);
    }

    private function event(string $type = 'payment_intent.succeeded'): array
    {
        return [
            'id'   => 'evt_test_' . $type,
            'type' => $type,
            'data' => [
                'object' => [
                    'id'              => 'pi_test_1',
                    'amount'          => 50000,
                    'amount_received' => 50000,
                    'currency'        => 'bdt',
                    'metadata'        => ['payment_uuid' => $this->payment->uuid],
                ],
            ],
        ];
    }

    private function send(string $body, ?string $signature): \Illuminate\Testing\TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($signature !== null) {
            $server['HTTP_STRIPE_SIGNATURE'] = $signature;
        }

        return $this->call('POST', '/api/v1/payments/webhook/stripe', [], [], [], $server, $body);
    }

    private function signedHeader(string $body, ?string $secret = null, ?int $timestamp = null): string
    {
        $timestamp ??= time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret ?? self::SECRET);

        return "t={$timestamp},v1={$signature}";
    }

    public function test_a_signed_payment_intent_settles_the_payment(): void
    {
        $body = json_encode($this->event());

        $this->send($body, $this->signedHeader($body))
            ->assertOk()
            ->assertJsonPath('data.status', PaymentWebhookEvent::STATUS_PROCESSED);

        $payment = $this->payment->fresh();
        $this->assertSame('paid', $payment->payment_status);
        $this->assertNotNull($payment->paid_at);

        $this->assertSame('paid', $payment->order->fresh()->payment_status);
    }

    public function test_a_missing_signature_is_rejected_and_changes_nothing(): void
    {
        $this->send(json_encode($this->event()), null)->assertStatus(400);

        $this->assertSame('pending', $this->payment->fresh()->payment_status);
        $this->assertSame(0, PaymentWebhookEvent::count());
    }

    public function test_a_signature_from_the_wrong_secret_is_rejected(): void
    {
        $body = json_encode($this->event());

        $this->send($body, $this->signedHeader($body, 'whsec_wrong'))->assertStatus(400);

        $this->assertSame('pending', $this->payment->fresh()->payment_status);
    }

    public function test_a_stale_signature_is_rejected(): void
    {
        $body = json_encode($this->event());

        $this->send($body, $this->signedHeader($body, null, time() - 900))->assertStatus(400);

        $this->assertSame('pending', $this->payment->fresh()->payment_status);
    }

    public function test_a_tampered_body_is_rejected(): void
    {
        $body = json_encode($this->event());
        $header = $this->signedHeader($body);

        $tampered = str_replace('50000', '100', $body);

        $this->send($tampered, $header)->assertStatus(400);

        $this->assertSame('pending', $this->payment->fresh()->payment_status);
    }

    public function test_a_replayed_event_is_duplicate_and_not_applied_twice(): void
    {
        $body = json_encode($this->event());
        $header = $this->signedHeader($body);

        $this->send($body, $header)->assertOk();
        $this->send($body, $header)->assertOk()->assertJsonPath('data.status', 'duplicate');

        $this->assertSame(1, PaymentWebhookEvent::count());
    }

    public function test_an_amount_mismatch_is_disputed_not_paid(): void
    {
        $event = $this->event();
        $event['data']['object']['amount_received'] = 100;
        $event['data']['object']['amount'] = 100;

        $body = json_encode($event);

        $this->send($body, $this->signedHeader($body))
            ->assertOk()
            ->assertJsonPath('data.status', PaymentWebhookEvent::STATUS_DISPUTED);

        $this->assertSame('pending', $this->payment->fresh()->payment_status);
    }

    public function test_a_failed_intent_marks_the_payment_failed(): void
    {
        $body = json_encode($this->event('payment_intent.payment_failed'));

        $this->send($body, $this->signedHeader($body))->assertOk();

        $this->assertSame('failed', $this->payment->fresh()->payment_status);
    }
}
