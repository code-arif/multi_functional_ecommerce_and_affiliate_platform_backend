<?php

namespace Modules\Vendor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Vendor\Exceptions\ImmutableLedgerEntryException;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorWalletTransaction;
use Tests\TestCase;

/**
 * T7 — the wallet ledger is append-only. Corrections must be new compensating
 * entries, never edits or deletes.
 */
class WalletLedgerAppendOnlyTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendor = Vendor::factory()->create();
    }

    public function test_a_ledger_entry_can_be_booked(): void
    {
        $entry = $this->entry(['amount' => 100.00, 'balance_before' => 0, 'balance_after' => 100.00]);

        $this->assertDatabaseHas('vendor_wallet_transactions', [
            'id'     => $entry->id,
            'amount' => 100.00,
        ]);
    }

    public function test_financial_fields_cannot_be_edited(): void
    {
        $entry = $this->entry();

        $this->expectException(ImmutableLedgerEntryException::class);

        $entry->update(['amount' => 999.00]);
    }

    public function test_balances_and_references_cannot_be_edited(): void
    {
        $entry = $this->entry();

        $this->expectException(ImmutableLedgerEntryException::class);

        $entry->update(['balance_after' => 5000.00, 'reference_id' => 42]);
    }

    public function test_ledger_entries_cannot_be_deleted(): void
    {
        $entry = $this->entry();

        $this->expectException(ImmutableLedgerEntryException::class);

        $entry->delete();
    }

    public function test_only_the_payout_lifecycle_status_may_transition(): void
    {
        $entry = $this->entry(['status' => 'pending']);

        $entry->update(['status' => 'completed']);

        $this->assertSame('completed', $entry->fresh()->status);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function entry(array $overrides = []): VendorWalletTransaction
    {
        return VendorWalletTransaction::create(array_merge([
            'vendor_id'      => $this->vendor->id,
            'type'           => 'commission',
            'amount'         => 100.00,
            'balance_before' => 0.00,
            'balance_after'  => 100.00,
            'description'    => 'Test entry',
            'status'         => 'completed',
        ], $overrides));
    }
}
