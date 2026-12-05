<?php

namespace Modules\Payments\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Services\PaymentGatewayService;
use Tests\TestCase;

class UnimplementedGatewayGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_online_gateways_ship_disabled(): void
    {
        PaymentGateway::seedDefaults();

        foreach (['bkash', 'nagad', 'sslcommerz'] as $code) {
            $this->assertFalse(
                (bool) PaymentGateway::where('code', $code)->value('is_active'),
                "{$code} must ship disabled until its driver can collect money."
            );
        }
    }

    public function test_gateways_without_a_driver_stay_hidden_even_if_activated(): void
    {
        PaymentGateway::seedDefaults();

        // Simulate an admin toggling one on, or a database that still has it active.
        PaymentGateway::whereIn('code', ['bkash', 'nagad'])->update(['is_active' => true]);
        Cache::forget(PaymentGateway::CACHE_KEY_PUBLIC);

        $codes = collect(app(PaymentGatewayService::class)->getPublicGateways(500.0))
            ->pluck('code')
            ->all();

        $this->assertContains('cod', $codes);
        $this->assertNotContains('bkash', $codes);
        $this->assertNotContains('nagad', $codes);
    }

    public function test_sslcommerz_is_offered_once_its_driver_and_row_are_enabled(): void
    {
        PaymentGateway::seedDefaults();

        $hidden = collect(app(PaymentGatewayService::class)->getPublicGateways(500.0))
            ->pluck('code')
            ->all();
        $this->assertNotContains('sslcommerz', $hidden, 'It must ship disabled until sandbox acceptance is signed off.');

        PaymentGateway::where('code', 'sslcommerz')->update(['is_active' => true]);
        Cache::forget(PaymentGateway::CACHE_KEY_PUBLIC);

        $visible = collect(app(PaymentGatewayService::class)->getPublicGateways(500.0))
            ->pluck('code')
            ->all();
        $this->assertContains('sslcommerz', $visible);
    }

    public function test_resolving_a_gateway_without_a_driver_is_rejected(): void
    {
        PaymentGateway::seedDefaults();
        PaymentGateway::where('code', 'bkash')->update(['is_active' => true]);

        $this->expectException(InvalidArgumentException::class);

        app(PaymentGatewayService::class)->resolveActiveGatewayOrFail('bkash', 500.0);
    }

    public function test_implemented_offline_and_online_gateways_still_resolve(): void
    {
        PaymentGateway::seedDefaults();
        PaymentGateway::whereIn('code', ['cod', 'stripe'])->update(['is_active' => true]);

        $service = app(PaymentGatewayService::class);

        $this->assertSame('cod', $service->resolveActiveGatewayOrFail('cod', 500.0)->code);
        $this->assertSame('stripe', $service->resolveActiveGatewayOrFail('stripe', 500.0)->code);
    }
}
