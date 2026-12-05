<?php

namespace Modules\Finance\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Finance\Models\PaymentReconciliationMismatch as Mismatch;
use Modules\Finance\Models\PaymentReconciliationRun as Run;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Tests\TestCase;

/**
 * T9 — finance can see which settlement days were reconciled, what disagreed,
 * and close each mismatch with a note.
 */
class PaymentReconciliationApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('admin');
    }

    public function test_admin_lists_reconciliation_runs(): void
    {
        $run = $this->makeRun(['status' => Run::STATUS_MISMATCHED, 'mismatch_count' => 1]);
        $this->makeRun(['status' => Run::STATUS_BALANCED, 'settled_on' => now()->subDay()->toDateString()]);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/reconciliation-runs')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('pagination.total', 2);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/reconciliation-runs?status=mismatched')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $run->uuid);
    }

    public function test_a_run_is_returned_with_its_mismatches(): void
    {
        $run = $this->makeRun();
        $this->mismatch($run, Mismatch::TYPE_AMOUNT_MISMATCH);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/admin/finance/reconciliation-runs/{$run->uuid}")
            ->assertOk()
            ->assertJsonPath('data.uuid', $run->uuid)
            ->assertJsonCount(1, 'data.mismatches')
            ->assertJsonPath('data.mismatches.0.type', Mismatch::TYPE_AMOUNT_MISMATCH);
    }

    public function test_open_mismatches_can_be_listed_and_filtered(): void
    {
        $run = $this->makeRun();
        $open = $this->mismatch($run, Mismatch::TYPE_MISSING_IN_APP);
        $this->mismatch($run, Mismatch::TYPE_AMOUNT_MISMATCH, ['resolved_at' => now()]);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/reconciliation-mismatches')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $open->uuid);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/reconciliation-mismatches?state=resolved')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/reconciliation-mismatches?type=missing_in_app')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', Mismatch::TYPE_MISSING_IN_APP);
    }

    public function test_resolving_a_mismatch_records_who_and_why(): void
    {
        $run = $this->makeRun();
        $mismatch = $this->mismatch($run, Mismatch::TYPE_MISSING_IN_APP);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/reconciliation-mismatches/{$mismatch->uuid}/resolve", [
                'note' => 'Provider settled against the wrong merchant reference; re-issued.',
            ])
            ->assertOk()
            ->assertJsonPath('data.resolved_by', $this->admin->id)
            ->assertJsonPath('data.resolution_note', 'Provider settled against the wrong merchant reference; re-issued.');

        $mismatch->refresh();
        $this->assertNotNull($mismatch->resolved_at);
        $this->assertSame($this->admin->id, $mismatch->resolved_by);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/finance/reconciliation-mismatches/{$mismatch->uuid}/resolve")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This mismatch is already resolved.');
    }

    public function test_a_customer_cannot_reach_the_reconciliation_console(): void
    {
        $customer = User::factory()->create(['status' => 'active']);
        $customer->assignRole('customer');

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/admin/finance/reconciliation-runs')
            ->assertStatus(403);
    }

    private function makeRun(array $overrides = []): Run
    {
        return Run::create(array_merge([
            'provider'       => 'sslcommerz',
            'settled_on'     => now()->toDateString(),
            'source'         => 'csv',
            'file_name'      => 'sslcommerz-' . now()->format('Ymd') . '.csv',
            'provider_rows'  => 1,
            'app_rows'       => 1,
            'matched_rows'   => 0,
            'mismatch_count' => 0,
            'status'         => Run::STATUS_BALANCED,
            'started_at'     => now(),
            'finished_at'    => now(),
        ], $overrides));
    }

    private function mismatch(Run $run, string $type, array $overrides = []): Mismatch
    {
        return $run->mismatches()->create(array_merge([
            'type'                    => $type,
            'provider_transaction_id' => 'BANK-' . fake()->numerify('####'),
            'provider_amount'         => 90.00,
            'app_amount'              => 100.00,
            'provider_currency'       => 'BDT',
            'app_currency'            => 'BDT',
        ], $overrides));
    }
}
