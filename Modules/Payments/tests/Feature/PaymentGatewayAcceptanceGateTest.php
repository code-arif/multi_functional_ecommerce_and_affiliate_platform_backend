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
 * `is_active` is an admin switch, not evidence. This gate ties sellability to
 * `acceptance_tested_at` for live online gateways, while leaving offline
 * methods and sandbox runs (the way the test is performed) untouched.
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

    public function test_a_live_online_gateway_cannot_be_resolved_before_acceptance(): void
    {
        PaymentGateway::where('code', 'sslcommerz')->update(['is_active' => true, 'mode' => 'live']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not available yet');

        $this->service()->resolveActiveGatewayOrFail('sslcommerz', 500.0);
    }

    public function test_sandbox_mode_is_exempt_so_the_acceptance_run_is_possible(): void
    {
        PaymentGateway::where('code', 'sslcommerz')->update(['is_active' => true, 'mode' => 'sandbox']);

        $gateway = $this->service()->resolveActiveGatewayOrFail('sslcommerz', 500.0);

        $this->assertSame('sslcommerz', $gateway->code);
        $this->assertNull($gateway->acceptance_tested_at);
        $this->assertFalse($gateway->acceptancePending());
    }

    public function test_offline_gateways_never_need_acceptance(): void
    {
        PaymentGateway::where('code', 'cod')->update(['is_active' => true, 'mode' => 'live']);

        $gateway = $this->service()->resolveActiveGatewayOrFail('cod', 500.0);

        $this->assertSame('cod', $gateway->code);
    }

    public function test_public_listing_hides_an_untested_live_gateway_until_it_is_signed_off(): void
    {
        PaymentGateway::where('code', 'sslcommerz')->update(['is_active' => true, 'mode' => 'live']);
        Cache::forget(PaymentGateway::CACHE_KEY_PUBLIC);

        $hidden = collect($this->service()->getPublicGateways(500.0))->pluck('code')->all();
        $this->assertNotContains('sslcommerz', $hidden);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/admin/payments/gateways/sslcommerz', [
                'mark_acceptance_tested' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.acceptance_pending', false);

        Cache::forget(PaymentGateway::CACHE_KEY_PUBLIC);

        $visible = collect($this->service()->getPublicGateways(500.0))->pluck('code')->all();
        $this->assertContains('sslcommerz', $visible);
    }

    public function test_admin_sign_off_records_the_time_and_unblocks_checkout(): void
    {
        PaymentGateway::where('code', 'sslcommerz')->update(['is_active' => true, 'mode' => 'live']);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/admin/payments/gateways/sslcommerz', [
                'mark_acceptance_tested' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.acceptance_pending', false);

        $gateway = PaymentGateway::where('code', 'sslcommerz')->firstOrFail();
        $this->assertNotNull($gateway->acceptance_tested_at);
        $this->assertSame('sslcommerz', $this->service()->resolveActiveGatewayOrFail('sslcommerz', 500.0)->code);
    }

    public function test_sign_off_can_be_withdrawn(): void
    {
        PaymentGateway::where('code', 'sslcommerz')->update([
            'is_active'            => true,
            'mode'                 => 'live',
            'acceptance_tested_at' => now()->subDay(),
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/admin/payments/gateways/sslcommerz', [
                'mark_acceptance_tested' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.acceptance_pending', true);

        $this->assertNull(PaymentGateway::where('code', 'sslcommerz')->value('acceptance_tested_at'));

        $this->expectException(InvalidArgumentException::class);
        $this->service()->resolveActiveGatewayOrFail('sslcommerz', 500.0);
    }
}
