<?php

namespace Modules\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Finance\Models\VendorPayoutRequest;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorWalletTransaction;
use Tests\TestCase;

/**
 * T7 — `finance:verify-wallets` proves the cached vendor totals still match the
 * append-only ledger, and can repair the cache when the ledger itself is sound.
 */
class VerifyWalletsCommandTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendor = Vendor::factory()->create();
    }

    public function test_a_reconciled_wallet_passes(): void
    {
        $this->book(100.00, 0.00, 100.00);
        $this->book(-20.00, 100.00, 80.00, 'refund');
        $this->vendor->update([
            'wallet_balance'  => 80.00,
            'total_earned'    => 80.00,
            'total_withdrawn' => 0.00,
        ]);

        $this->artisan('finance:verify-wallets')
            ->expectsOutputToContain('All wallets reconcile with the ledger.')
            ->assertExitCode(0);
    }

    public function test_drifted_balance_fails_and_is_fixed_from_the_ledger(): void
    {
        $this->book(100.00, 0.00, 100.00);
        $this->vendor->update([
            'wallet_balance' => 70.00,
            'total_earned'   => 100.00,
        ]);

        $this->artisan('finance:verify-wallets')->assertExitCode(1);

        $this->artisan('finance:verify-wallets --fix')->assertExitCode(0);

        $vendor = $this->vendor->fresh();
        $this->assertEquals(100.00, (float) $vendor->wallet_balance);
        $this->assertEquals(100.00, (float) $vendor->total_earned);
    }

    public function test_a_broken_chain_is_reported_and_never_overwritten(): void
    {
        // The amounts sum to 100 and the cache says 100, but the entry promises the
        // balance jumped by 90. The command must not "repair" a corrupt ledger.
        $this->book(100.00, 0.00, 90.00);
        $this->vendor->update([
            'wallet_balance' => 100.00,
            'total_earned'   => 100.00,
        ]);

        $this->artisan('finance:verify-wallets')->assertExitCode(1);
        $this->artisan('finance:verify-wallets --fix')->assertExitCode(1);

        $this->assertEquals(100.00, (float) $this->vendor->fresh()->wallet_balance);
    }

    public function test_withdrawn_total_is_reconciled_from_payout_requests(): void
    {
        VendorPayoutRequest::create([
            'vendor_id'      => $this->vendor->id,
            'amount'         => 50.00,
            'balance_before' => 50.00,
            'balance_after'  => 0.00,
            'status'         => 'approved',
        ]);

        $this->artisan('finance:verify-wallets')->assertExitCode(1);
        $this->artisan('finance:verify-wallets --fix')->assertExitCode(0);

        $this->assertEquals(50.00, (float) $this->vendor->fresh()->total_withdrawn);
    }

    public function test_json_output_is_machine_readable(): void
    {
        $this->book(100.00, 0.00, 100.00);
        $this->vendor->update([
            'wallet_balance' => 100.00,
            'total_earned'   => 100.00,
        ]);

        $this->artisan('finance:verify-wallets --json')
            ->expectsOutputToContain('"ok": true')
            ->assertExitCode(0);
    }

    private function book(float $amount, float $before, float $after, string $type = 'commission'): VendorWalletTransaction
    {
        return VendorWalletTransaction::create([
            'vendor_id'      => $this->vendor->id,
            'type'           => $type,
            'amount'         => $amount,
            'balance_before' => $before,
            'balance_after'  => $after,
            'description'    => 'Test entry',
            'status'         => 'completed',
        ]);
    }
}
