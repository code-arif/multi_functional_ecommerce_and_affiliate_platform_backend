<?php

namespace Modules\Payments\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Modules\Payments\Models\PaymentGateway;
use Modules\Payments\Services\PaymentGatewayService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * P1 T12 — a live online gateway may not take customer money until a real
 * transaction has been confirmed through it.
 *
 * `is_active` is an admin switch, not evidence. The gate ties sellability to
 * `acceptance_tested_at` for live online gateways, refuses to switch a gateway to
 * live without that record (instead of silently hiding it at checkout), and keeps
 * offline methods and sandbox runs — the way the test is performed — untouched.
 */
class PaymentGatewayAcceptanceGateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['settings.view', 'settings.manage', 'payments.view'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        PaymentGateway::seedDefaults();
    }

    private function service(): PaymentGatewayService
    {
        return app(PaymentGatewayService::class);
    }

    private function gateway(string $code): PaymentGateway
    {
        return PaymentGateway::where('code', $code)->firstOrFail();
    }

    public function test_an_untested_live_online_gateway_is_not_sellable(): void
    {
        $this->gateway('stripe')->update(['is_active' => true, 'mode' => 'live']);

        $this->assertTrue($this->gateway('stripe')->acceptancePending());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not available yet');

        $this->service()->resolveActiveGatewayOrFail('stripe', 500.0);
    }

    public function test_switching_a_gateway_to_live_without_acceptance_is_refused(): void
    {
        $this->gateway('stripe')->update(['is_active' => true, 'mode' => 'sandbox']);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/admin/payments/gateways/stripe', ['mode' => 'live'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // Nothing moved: it is still sandbox, still untested, and the error said why.
        $stripe = $this->gateway('stripe');
        $this->assertSame('sandbox', $stripe->mode);
        $this->assertNull($stripe->acceptance_tested_at);
    }

    public function test_switching_to_live_with_a_sign_off_in_the_same_request_is_allowed(): void
    {
        $this->gateway('stripe')->update(['is_active' => true, 'mode' => 'sandbox']);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/admin/payments/gateways/stripe', [
                'mode'                   => 'live',
                'mark_acceptance_tested' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.mode', 'live')
            ->assertJsonPath('data.acceptance_pending', false)
            ->assertJsonPath('data.is_sellable', true);

        $this->assertSame('stripe', $this->service()->resolveActiveGatewayOrFail('stripe', 500.0)->code);
    }

    public function test_creating_a_live_online_gateway_without_acceptance_is_refused(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/payments/gateways', [
                'code'                   => 'stripe_local',
                'driver'                 => 'stripe',
                'name'                   => 'Stripe (local)',
                'mode'                   => 'live',
                'requires_online_action' => true,
            ])
            ->assertStatus(422);

        $this->assertNull(PaymentGateway::where('code', 'stripe_local')->first());
    }

    public function test_sslcommerz_ships_with_its_sandbox_acceptance_recorded(): void
    {
        $sslcommerz = $this->gateway('sslcommerz');

        // The 2026-12-05 sandbox run is the evidence; the row carries it so going
        // live does not silently drop a working payment method from checkout.
        $this->assertNotNull($sslcommerz->acceptance_tested_at);
        $this->assertFalse($sslcommerz->acceptancePending());

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/admin/payments/gateways/sslcommerz', [
                'mode'      => 'live',
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.mode', 'live')
            ->assertJsonPath('data.is_sellable', true);

        Cache::forget(PaymentGateway::CACHE_KEY_PUBLIC);

        $visible = collect($this->service()->getPublicGateways(500.0))->pluck('code')->all();
        $this->assertContains('sslcommerz', $visible);
    }

    public function test_sandbox_mode_is_exempt_so_the_acceptance_run_is_possible(): void
    {
        $this->gateway('stripe')->update(['is_active' => true, 'mode' => 'sandbox']);

        $gateway = $this->service()->resolveActiveGatewayOrFail('stripe', 500.0);

        $this->assertSame('stripe', $gateway->code);
        $this->assertNull($gateway->acceptance_tested_at);
    }

    public function test_offline_gateways_never_need_acceptance(): void
    {
        $this->gateway('cod')->update(['is_active' => true, 'mode' => 'live']);

        $this->assertSame('cod', $this->service()->resolveActiveGatewayOrFail('cod', 500.0)->code);
    }

    public function test_public_listing_hides_an_untested_live_gateway_until_it_is_signed_off(): void
    {
        $this->gateway('stripe')->update(['is_active' => true, 'mode' => 'live']);
        Cache::forget(PaymentGateway::CACHE_KEY_PUBLIC);

        $hidden = collect($this->service()->getPublicGateways(500.0))->pluck('code')->all();
        $this->assertNotContains('stripe', $hidden);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/admin/payments/gateways/stripe', ['mark_acceptance_tested' => true])
            ->assertOk()
            ->assertJsonPath('data.acceptance_pending', false);

        Cache::forget(PaymentGateway::CACHE_KEY_PUBLIC);

        $visible = collect($this->service()->getPublicGateways(500.0))->pluck('code')->all();
        $this->assertContains('stripe', $visible);
    }

    public function test_sign_off_can_be_withdrawn(): void
    {
        $this->gateway('stripe')->update([
            'is_active'            => true,
            'mode'                 => 'live',
            'acceptance_tested_at' => now()->subDay(),
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/admin/payments/gateways/stripe', ['mark_acceptance_tested' => false])
            ->assertOk()
            ->assertJsonPath('data.acceptance_pending', true);

        $this->assertNull($this->gateway('stripe')->acceptance_tested_at);

        $this->expectException(InvalidArgumentException::class);
        $this->service()->resolveActiveGatewayOrFail('stripe', 500.0);
    }
}
