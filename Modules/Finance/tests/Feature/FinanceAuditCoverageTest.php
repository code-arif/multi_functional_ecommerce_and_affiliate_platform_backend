<?php

namespace Modules\Finance\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Models\ActivityLog;
use Modules\Finance\Models\CodCollection;
use Modules\Finance\Models\Commission;
use Modules\Finance\Models\VendorPayoutRequest;
use Modules\Finance\Models\VendorSettlement;
use Modules\Orders\Models\Order;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

/**
 * P5 — audit coverage on the money paths.
 *
 * Every financial action writes an activity_logs row naming the actor, the
 * subject and the change, so the admin Activity Log can answer "who paid this
 * vendor, and when".
 */
class FinanceAuditCoverageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Vendor $vendor;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        $owner = User::create([
            'name'     => 'Audit Vendor',
            'email'    => 'audit-vendor@example.com',
            'phone'    => '+8801712345678',
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $owner->assignRole('vendor');

        $this->vendor = Vendor::create([
            'user_id'         => $owner->id,
            'shop_name'       => 'Audit Shop',
            'slug'            => 'audit-shop',
            'status'          => 'active',
            'commission_rate' => 10,
            'commission_type' => 'percentage',
            'wallet_balance'  => 0,
        ]);

        $this->order = Order::create([
            'user_id'        => $owner->id,
            'vendor_id'      => $this->vendor->id,
            'order_number'   => 'ORD-AUDIT-1',
            'subtotal'       => 1000.00,
            'shipping_charge' => 0,
            'tax_amount'     => 0,
            'total_amount'   => 1000.00,
            'status'         => 'delivered',
            'payment_status' => 'paid',
            'delivered_at'   => now(),
            'tracking_token' => 'tok-audit-1',
            'shipping_name'  => 'Audit Buyer',
            'shipping_phone' => '01911000999',
            'shipping_address_line1' => 'House 9, Banani',
            'shipping_city'  => 'Dhaka',
            'shipping_country' => 'Bangladesh',
        ]);

        $this->admin = User::create([
            'name'     => 'Audit Admin',
            'email'    => 'audit-admin@example.com',
            'phone'    => '+8801799999999',
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $this->admin->assignRole('super-admin');
    }

    private function payout(): VendorPayoutRequest
    {
        return VendorPayoutRequest::create([
            'vendor_id'      => $this->vendor->id,
            'amount'         => 150.00,
            'balance_before' => 150.00,
            'balance_after'  => 0,
            'payment_method' => 'bank',
            'status'         => 'pending',
        ]);
    }

    public function test_commission_approval_writes_an_audit_row_with_the_actor_and_diff(): void
    {
        $commission = Commission::create([
            'order_id'          => $this->order->id,
            'vendor_id'         => $this->vendor->id,
            'order_total'       => 1000.00,
            'commission_base'   => 1000.00,
            'commission_rate'   => 10.00,
            'commission_type'   => 'percentage',
            'commission_source' => 'vendor',
            'commission_amount' => 100.00,
            'net_earning'       => 900.00,
            'status'            => 'pending',
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/commissions/{$commission->uuid}/approve")
            ->assertOk();

        $log = ActivityLog::query()->where('action', 'commission.approved')->firstOrFail();
        $this->assertSame('finance', $log->module);
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame(Commission::class, $log->subject_type);
        $this->assertSame($commission->id, $log->subject_id);
        $this->assertSame('approved', $log->new_values['status']);
        $this->assertSame(900.0, (float) $log->new_values['net_earning']);
    }

    public function test_the_payout_lifecycle_is_fully_audited(): void
    {
        $payout = $this->payout();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/payouts/{$payout->uuid}/approve")
            ->assertOk();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/payouts/{$payout->uuid}/complete")
            ->assertOk();

        $actions = ActivityLog::query()
            ->where('subject_type', VendorPayoutRequest::class)
            ->where('subject_id', $payout->id)
            ->orderBy('id')
            ->pluck('action')
            ->all();

        $this->assertSame(['payout.approved', 'payout.completed'], $actions);

        $rejected = $this->payout();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/payouts/{$rejected->uuid}/reject", ['reason' => 'Wrong bank'])
            ->assertOk();

        $log = ActivityLog::query()->where('action', 'payout.rejected')->firstOrFail();
        $this->assertSame('Wrong bank', $log->new_values['admin_notes']);
        $this->assertSame($this->admin->id, $log->user_id);
    }

    public function test_cod_and_settlements_are_audited(): void
    {
        $cod = CodCollection::create([
            'order_id'          => $this->order->id,
            'vendor_id'         => $this->vendor->id,
            'expected_amount'   => 500.00,
            'collected_amount'  => 500.00,
            'courier_fee'       => 0,
            'settlement_status' => CodCollection::STATUS_COLLECTED_BY_COURIER,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/cod-collections/{$cod->uuid}/remit", ['collected_amount' => 500, 'courier_fee' => 25])
            ->assertOk();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/cod-collections/{$cod->uuid}/settle")
            ->assertOk();

        $this->assertDatabaseHas('activity_logs', ['action' => 'cod.remitted', 'subject_id' => $cod->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'cod.settled', 'subject_id' => $cod->id]);

        $remit = ActivityLog::query()->where('action', 'cod.remitted')->firstOrFail();
        $this->assertSame(475.0, (float) $remit->new_values['net_remittable_amount']);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/finance/settlements/generate', [
                'vendor_uuid' => $this->vendor->uuid,
                'start_date'  => now()->subDays(3)->toDateString(),
                'end_date'    => now()->toDateString(),
            ])
            ->assertCreated();

        $settlement = VendorSettlement::where('uuid', $response->json('data.uuid'))->firstOrFail();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/settlements/{$settlement->uuid}/finalize")
            ->assertOk();

        $this->assertDatabaseHas('activity_logs', ['action' => 'settlement.generated', 'subject_id' => $settlement->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settlement.finalized', 'subject_id' => $settlement->id]);
    }

    public function test_the_activity_log_is_queryable_through_the_admin_endpoint(): void
    {
        $payout = $this->payout();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/payouts/{$payout->uuid}/approve")
            ->assertOk();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/logs?module=finance&action=payout.approved')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'payout.approved')
            ->assertJsonPath('data.0.user.id', $this->admin->id);
    }
}
