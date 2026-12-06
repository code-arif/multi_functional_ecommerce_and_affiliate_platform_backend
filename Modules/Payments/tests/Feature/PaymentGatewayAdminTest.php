<?php

namespace Modules\Payments\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Payments\Models\PaymentGateway;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentGatewayAdminTest extends TestCase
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
    }

    public function test_public_gateways_endpoint_returns_cod_enabled_without_exposing_secrets(): void
    {
        $res = $this->getJson('/api/v1/payments/gateways?amount=500');

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['code' => 'cod', 'eligible' => true]);

        $data = $res->json('data');
        $this->assertArrayNotHasKey('credentials', $data[0] ?? []);
    }

    public function test_admin_can_configure_toggle_and_mask_credentials(): void
    {
        $listRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/payments/gateways');

        $listRes->assertOk();
        $stripe = collect($listRes->json('data'))->firstWhere('code', 'stripe');
        $this->assertNotNull($stripe);

        // Update credentials & COD fee
        $updateRes = $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/admin/payments/gateways/{$stripe['uuid']}", [
                // Going live now requires an acceptance record in the same request;
                // this test is about credential masking, not the gate itself.
                'mode'                   => 'live',
                'mark_acceptance_tested' => true,
                'fee_type'    => 'fixed',
                'fee_amount'  => 15,
                'credentials' => [
                    'publishable_key' => 'pk_test_123',
                    'secret_key'      => 'sk_test_supersecret',
                ],
            ]);

        $updateRes->assertOk()
            ->assertJsonPath('data.credentials.publishable_key', 'pk_test_123')
            ->assertJsonPath('data.credentials.secret_key', '********');

        // Sending masked placeholder again must preserve existing secret key
        $preserveRes = $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/admin/payments/gateways/{$stripe['uuid']}", [
                'credentials' => [
                    'publishable_key' => 'pk_test_123',
                    'secret_key'      => '********',
                ],
            ]);
        $preserveRes->assertOk();
        $freshStripe = PaymentGateway::where('code', 'stripe')->first();
        $this->assertEquals('sk_test_supersecret', $freshStripe->credentials['secret_key'] ?? null);

        // Toggle active status
        $toggleRes = $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/admin/payments/gateways/{$stripe['uuid']}/toggle");
        $toggleRes->assertOk()->assertJsonPath('data.is_active', true);

        // Create and delete custom manual gateway, while protecting core COD from deletion
        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/payments/gateways', [
                'code'     => 'rocket_manual',
                'name'     => 'Rocket Manual Transfer',
                'category' => 'manual',
                'driver'   => 'manual',
            ]);
        $createRes->assertCreated();
        $customUuid = $createRes->json('data.uuid');

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/admin/payments/gateways/{$customUuid}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSoftDeleted('payment_gateways', ['uuid' => $customUuid]);

        // Trashed list and restore
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/payments/gateways/trashed')
            ->assertOk()
            ->assertJsonFragment(['uuid' => $customUuid]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/payments/gateways/{$customUuid}/restore")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        // Default gateway (cod) cannot be deleted until another default is set
        $cod = PaymentGateway::where('code', 'cod')->first();
        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/admin/payments/gateways/{$cod->uuid}")
            ->assertStatus(422);
    }
}
