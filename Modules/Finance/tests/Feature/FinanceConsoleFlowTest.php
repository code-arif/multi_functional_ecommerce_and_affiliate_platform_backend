<?php

namespace Modules\Finance\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Finance\Models\CodCollection;
use Modules\Finance\Models\Commission;
use Modules\Finance\Models\VendorPayoutRequest;
use Modules\Finance\Models\VendorSettlement;
use Modules\Orders\Models\Order;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * P5 — the admin finance console, exercised through the API it drives.
 *
 * Commission approval queue, payout batch actions (approve/reject/complete), COD
 * remittance then settlement, and settlement generation/finalisation. The tests
 * also pin the state-machine guards the console relies on, so a double click in
 * the UI cannot pay a vendor twice.
 */
class FinanceConsoleFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Vendor $vendor;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        $vendorUser = User::create([
            'name'     => 'Console Vendor',
            'email'    => 'console-vendor@example.com',
            'phone'    => '+8801711111111',
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $vendorUser->assignRole('vendor');

        $this->vendor = Vendor::create([
            'user_id'         => $vendorUser->id,
            'shop_name'       => 'Console Shop',
            'slug'            => 'console-shop',
            'status'          => 'active',
            'commission_rate' => 10,
            'commission_type' => 'percentage',
            'wallet_balance'  => 100,
            'total_earned'    => 200,
            'total_withdrawn' => 0,
        ]);

        $this->order = Order::create([
            'user_id'        => $vendorUser->id,
            'vendor_id'      => $this->vendor->id,
            'order_number'   => 'ORD-CONSOLE-1',
            'subtotal'       => 1000.00,
            'shipping_charge' => 0,
            'tax_amount'     => 0,
            'discount_amount' => 0,
            'total_amount'   => 1000.00,
            'status'         => 'delivered',
            'payment_status' => 'paid',
            'delivered_at'   => now(),
            'tracking_token' => 'tok-console-1',
            'shipping_name'  => 'Console Buyer',
            'shipping_phone' => '01911000777',
            'shipping_address_line1' => 'House 7, Banani',
            'shipping_city'  => 'Dhaka',
            'shipping_country' => 'Bangladesh',
        ]);

        $this->admin = $this->adminWith('super-admin');
    }

    private function adminWith(string $role): User
    {
        $user = User::create([
            'name'     => ucfirst($role) . ' ' . uniqid(),
            'email'    => $role . '-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function commission(string $status = 'pending'): Commission
    {
        return Commission::create([
            'order_id'         => $this->order->id,
            'vendor_id'        => $this->vendor->id,
            'order_total'      => 1000.00,
            'commission_base'  => 1000.00,
            'commission_rate'  => 10.00,
            'commission_type'  => 'percentage',
            'commission_source' => 'vendor',
            'commission_amount' => 100.00,
            'net_earning'      => 900.00,
            'status'           => $status,
        ]);
    }

    private function payout(string $status = 'pending', float $amount = 200.00): VendorPayoutRequest
    {
        return VendorPayoutRequest::create([
            'vendor_id'      => $this->vendor->id,
            'amount'         => $amount,
            'balance_before' => 300.00,
            'balance_after'  => 100.00,
            'payment_method' => 'bank',
            'status'         => $status,
        ]);
    }

    private function cod(string $status = CodCollection::STATUS_PENDING): CodCollection
    {
        return CodCollection::create([
            'order_id'          => $this->order->id,
            'vendor_id'         => $this->vendor->id,
            'expected_amount'   => 500.00,
            'collected_amount'  => 500.00,
            'courier_fee'       => 0,
            'settlement_status' => $status,
        ]);
    }

    public function test_the_commission_queue_lists_pending_work_and_approval_empties_it(): void
    {
        $commission = $this->commission();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/commissions?status=pending')
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $commission->uuid);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/commissions/{$commission->uuid}/approve")
            ->assertOk();

        $this->assertSame('approved', $commission->fresh()->status);
        $this->assertSame(1000.0, (float) $this->vendor->fresh()->wallet_balance, 'wallet credits the 900 net earning');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/commissions?status=pending')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // A second click on an approved row is refused, not paid twice.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/commissions/{$commission->uuid}/approve")
            ->assertStatus(400);

        $this->assertSame(1000.0, (float) $this->vendor->fresh()->wallet_balance);
    }

    public function test_a_payout_batch_approves_then_completes_and_pays_out_once(): void
    {
        $a = $this->payout('pending', 200.00);
        $b = $this->payout('pending', 50.00);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/payouts?status=pending')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        foreach ([$a, $b] as $payout) {
            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/v1/admin/finance/payouts/{$payout->uuid}/approve")
                ->assertOk()
                ->assertJsonPath('data.status', 'approved');
        }

        $this->assertSame(250.0, (float) $this->vendor->fresh()->total_withdrawn, 'approval moves the withdrawn counter');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/payouts/{$a->uuid}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertNotNull($a->fresh()->completed_at);

        // Completing twice is a 400, not a second transfer.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/payouts/{$a->uuid}/complete")
            ->assertStatus(400);

        $this->assertSame(250.0, (float) $this->vendor->fresh()->total_withdrawn);
    }

    public function test_rejecting_a_payout_requires_a_reason_and_leaves_the_money_alone(): void
    {
        $payout = $this->payout();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/payouts/{$payout->uuid}/reject", [])
            ->assertStatus(422);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/payouts/{$payout->uuid}/reject", ['reason' => 'Bank details do not match'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $fresh = $payout->fresh();
        $this->assertSame('rejected', $fresh->status);
        $this->assertSame('Bank details do not match', $fresh->admin_notes);
        $this->assertSame(0.0, (float) $this->vendor->fresh()->total_withdrawn);
    }

    public function test_cod_is_remitted_then_settled_and_the_commission_is_released(): void
    {
        $commission = $this->commission();
        $cod = $this->cod();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/cod-collections/{$cod->uuid}/remit", [
                'collected_amount' => 500.00,
                'courier_fee'      => 50.00,
                'reference_code'   => 'REM-778',
            ])
            ->assertOk();

        $remitted = $cod->fresh();
        $this->assertSame(CodCollection::STATUS_REMITTED_TO_PLATFORM, $remitted->settlement_status);
        $this->assertSame(450.0, (float) $remitted->net_remittable_amount);
        $this->assertSame('REM-778', $remitted->reference_code);
        $this->assertNotNull($remitted->courier_remitted_at);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/cod-collections/{$cod->uuid}/settle")
            ->assertOk();

        $settled = $cod->fresh();
        $this->assertSame(CodCollection::STATUS_SETTLED_TO_VENDOR, $settled->settlement_status);
        $this->assertNotNull($settled->vendor_settled_at);

        // Settling releases the earnings that were waiting for the money.
        $this->assertSame('approved', $commission->fresh()->status);
        $this->assertSame(1000.0, (float) $this->vendor->fresh()->wallet_balance);
    }

    public function test_a_settlement_is_generated_for_a_period_then_finalised(): void
    {
        $period = now()->format('Y-m-d');

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/finance/settlements/generate', [
                'vendor_uuid' => $this->vendor->uuid,
                'start_date'  => now()->subDays(7)->format('Y-m-d'),
                'end_date'    => $period,
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_draft', true);

        $uuid = $response->json('data.uuid');
        $this->assertSame(1000.0, (float) $response->json('data.total_sales'));

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/settlements?vendor_uuid=' . $this->vendor->uuid)
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        $settlement = VendorSettlement::where('uuid', $uuid)->firstOrFail();
        $this->assertSame('draft', $settlement->status);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/settlements/{$settlement->uuid}/finalize")
            ->assertOk()
            ->assertJsonPath('data.is_finalized', true);

        $this->assertNotNull($settlement->fresh()->finalized_at);
    }

    public function test_a_support_admin_cannot_approve_commissions_or_payouts(): void
    {
        $commission = $this->commission();
        $payout = $this->payout();
        $support = $this->adminWith('support');

        $this->actingAs($support, 'sanctum')
            ->postJson("/api/v1/admin/finance/commissions/{$commission->uuid}/approve")
            ->assertStatus(403);

        $this->actingAs($support, 'sanctum')
            ->postJson("/api/v1/admin/finance/payouts/{$payout->uuid}/approve")
            ->assertStatus(403);

        $this->assertSame('pending', $commission->fresh()->status);
        $this->assertSame('pending', $payout->fresh()->status);

        // Reads stay open for a role that only holds finance.view (`support` gains
        // it for this test; the API gate keys on the permission, not the role).
        \Spatie\Permission\Models\Role::findByName('support', 'web')->givePermissionTo('finance.view');

        $this->actingAs($support, 'sanctum')
            ->getJson('/api/v1/admin/finance/commissions')
            ->assertOk();
    }
}
