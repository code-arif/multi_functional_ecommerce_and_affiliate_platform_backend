<?php

namespace Modules\Payments\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Services\SslcommerzGateway;
use Tests\TestCase;

/**
 * Contract tests for the hosted SSLCommerz driver (no network: Http::fake()).
 */
class SslcommerzGatewayTest extends TestCase
{
    use RefreshDatabase;

    public function test_charge_requires_credentials(): void
    {
        $result = $this->driver([])->charge([
            'payment_uuid' => 'uuid-1',
            'amount'       => 945.00,
            'currency'     => 'BDT',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('credentials are not configured', $result['message']);
    }

    public function test_charge_returns_the_hosted_redirect_url(): void
    {
        Http::fake([
            'sandbox.sslcommerz.com/gwprocess/v4/api.php*' => Http::response([
                'status'         => 'SUCCESS',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/EasyCheckOut/test-session',
                'sessionkey'     => 'SESSION-1',
            ], 200),
        ]);

        $result = $this->driver()->charge([
            'payment_uuid' => 'uuid-1',
            'amount'       => 945.00,
            'currency'     => 'BDT',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('pending', $result['status']);
        $this->assertSame('https://sandbox.sslcommerz.com/EasyCheckOut/test-session', $result['redirect_url']);
        $this->assertSame('SESSION-1', $result['session_key']);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'gwprocess/v4/api.php')
            && $request['tran_id'] === 'uuid-1'
            && $request['total_amount'] === '945.00'
            && $request['store_id'] === 'testbox');
    }

    public function test_charge_reports_a_provider_rejection(): void
    {
        Http::fake([
            'sandbox.sslcommerz.com/gwprocess/v4/api.php*' => Http::response([
                'status'       => 'FAILED',
                'failedreason' => 'Store does not exist',
            ], 200),
        ]);

        $result = $this->driver()->charge([
            'payment_uuid' => 'uuid-1',
            'amount'       => 945.00,
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('Store does not exist', $result['message']);
    }

    public function test_refund_returns_the_provider_reference(): void
    {
        Http::fake([
            'sandbox.sslcommerz.com/validator/api/merchantTransIDvalidationAPI.php*' => Http::response([
                'status'        => 'SUCCESS',
                'refund_ref_id' => 'REF-9001',
            ], 200),
        ]);

        $result = $this->driver()->refund('BANK-1001', 100.00);

        $this->assertTrue($result['success']);
        $this->assertSame('REF-9001', $result['refund_id']);
    }

    public function test_refund_reports_a_provider_failure(): void
    {
        Http::fake([
            'sandbox.sslcommerz.com/validator/api/merchantTransIDvalidationAPI.php*' => Http::response([
                'status'      => 'FAILED',
                'errorReason' => 'Insufficient balance',
            ], 200),
        ]);

        $result = $this->driver()->refund('BANK-1001', 100.00);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Insufficient balance', $result['message']);
    }

    public function test_webhook_accepts_a_validated_transaction(): void
    {
        Http::fake([
            'sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => Http::response([
                'status'       => 'VALID',
                'tran_id'      => 'uuid-1',
                'val_id'       => 'VAL-1',
                'bank_tran_id' => 'BANK-1',
                'amount'       => '945.00',
                'currency'     => 'BDT',
            ], 200),
        ]);

        $result = $this->driver()->verifyWebhook(['tran_id' => 'uuid-1', 'val_id' => 'VAL-1'], '');

        $this->assertTrue($result->valid);
        $this->assertSame('paid', $result->outcome);
        $this->assertSame('BANK-1', $result->transactionId);
        $this->assertSame(945.00, $result->amount);
    }

    public function test_webhook_rejects_a_forged_signature(): void
    {
        $result = $this->driver()->verifyWebhook([
            'tran_id'     => 'uuid-1',
            'val_id'      => 'VAL-1',
            'verify_sign' => 'DEADBEEFDEADBEEFDEADBEEFDEADBEEF',
        ], '');

        $this->assertFalse($result->valid);
        $this->assertStringContainsString('signature', $result->message);
    }

    private function driver(array $credentials = ['store_id' => 'testbox', 'store_password' => 'qwerty']): SslcommerzGateway
    {
        PaymentGateway::seedDefaults();

        $gateway = PaymentGateway::where('code', 'sslcommerz')->firstOrFail();
        $gateway->update(['mode' => 'sandbox', 'credentials' => $credentials]);

        $driver = new SslcommerzGateway();
        $driver->configure($gateway->fresh());

        return $driver;
    }
}
