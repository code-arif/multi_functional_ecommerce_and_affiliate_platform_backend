<?php

namespace Modules\Finance\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Modules\Finance\Models\VendorPayoutRequest;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorWalletTransaction;

class VerifyWalletsCommand extends Command
{
    protected $signature = 'finance:verify-wallets
        {--vendor= : Only verify one vendor (UUID or numeric id)}
        {--fix : Rewrite the cached vendor totals to match the ledger}
        {--json : Emit machine-readable output}';

    protected $description = 'Reconcile vendor wallet balances and lifetime totals against the append-only wallet ledger.';

    public function handle(): int
    {
        $vendors = $this->vendors();

        if ($vendors->isEmpty()) {
            $this->error('No vendors matched the given --vendor filter.');

            return self::FAILURE;
        }

        $fix = (bool) $this->option('fix');
        $results = [];
        $hasDrift = false;

        foreach ($vendors as $vendor) {
            $result = $this->reconcile($vendor, $fix);
            $hasDrift = $hasDrift || ! $result['ok'];
            $results[] = $result;
        }

        if ($this->option('json')) {
            $this->line(json_encode([
                'ok'      => ! $hasDrift,
                'vendors' => $results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->render($results);
        }

        return $hasDrift ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return Collection<int, Vendor>
     */
    private function vendors(): Collection
    {
        $filter = $this->option('vendor');

        return Vendor::query()
            ->when($filter, function ($query) use ($filter) {
                $query->where(function ($inner) use ($filter) {
                    $inner->where('uuid', $filter);

                    if (ctype_digit((string) $filter)) {
                        $inner->orWhere('id', (int) $filter);
                    }
                });
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function reconcile(Vendor $vendor, bool $fix): array
    {
        $entries = VendorWalletTransaction::query()
            ->where('vendor_id', $vendor->id)
            ->whereNotIn('status', ['failed', 'cancelled'])
            ->orderBy('id')
            ->get(['id', 'type', 'amount', 'balance_before', 'balance_after']);

        $running = 0.0;
        $chainErrors = [];

        foreach ($entries as $entry) {
            $amount = round((float) $entry->amount, 2);
            $before = round((float) $entry->balance_before, 2);
            $after = round((float) $entry->balance_after, 2);

            if ($before !== $running) {
                $chainErrors[] = "entry #{$entry->id}: balance_before {$before} does not match running balance {$running}";
            }

            if ($after !== round($before + $amount, 2)) {
                $chainErrors[] = "entry #{$entry->id}: balance_after {$after} != before + amount";
            }

            $running = round($running + $amount, 2);
        }

        $ledgerBalance = $running;
        $ledgerEarned = round((float) $entries
            ->whereIn('type', ['commission', 'refund'])
            ->sum('amount'), 2);
        $withdrawn = round((float) VendorPayoutRequest::query()
            ->where('vendor_id', $vendor->id)
            ->whereIn('status', ['approved', 'completed'])
            ->sum('amount'), 2);

        $stored = [
            'wallet_balance'  => round((float) $vendor->wallet_balance, 2),
            'total_earned'    => round((float) $vendor->total_earned, 2),
            'total_withdrawn' => round((float) $vendor->total_withdrawn, 2),
        ];

        $expected = [
            'wallet_balance'  => $ledgerBalance,
            'total_earned'    => $ledgerEarned,
            'total_withdrawn' => $withdrawn,
        ];

        $mismatches = [];
        foreach ($expected as $field => $value) {
            if ($stored[$field] !== $value) {
                $mismatches[] = "{$field}: stored {$stored[$field]} != expected {$value}";
            }
        }

        $ok = $chainErrors === [] && $mismatches === [];
        $fixed = false;

        // Never "fix" a ledger whose own chain is broken: the cache may be the only
        // honest number left, and silently overwriting it would hide the corruption.
        if (! $ok && $fix && $chainErrors === []) {
            Vendor::whereKey($vendor->id)->update($expected);
            $fixed = true;
            $ok = true;
            $stored = $expected;
            $mismatches = [];
        }

        return [
            'vendor_id'       => $vendor->id,
            'vendor_uuid'     => $vendor->uuid,
            'shop_name'       => $vendor->shop_name,
            'stored'          => $stored,
            'expected'        => $expected,
            'delta'           => round($stored['wallet_balance'] - $expected['wallet_balance'], 2),
            'ledger_entries'  => $entries->count(),
            'chain_errors'    => $chainErrors,
            'mismatches'      => $mismatches,
            'fixed'           => $fixed,
            'ok'              => $ok,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $results
     */
    private function render(array $results): void
    {
        $this->table(
            ['Vendor', 'ID', 'Entries', 'Stored', 'Ledger', 'Delta', 'Earned', 'Withdrawn', 'Chain', 'Status'],
            array_map(fn (array $result) => [
                $result['shop_name'],
                $result['vendor_id'],
                $result['ledger_entries'],
                number_format($result['stored']['wallet_balance'], 2, '.', ''),
                number_format($result['expected']['wallet_balance'], 2, '.', ''),
                number_format($result['delta'], 2, '.', ''),
                number_format($result['stored']['total_earned'], 2, '.', ''),
                number_format($result['stored']['total_withdrawn'], 2, '.', ''),
                $result['chain_errors'] === [] ? 'ok' : count($result['chain_errors']) . ' issue(s)',
                $result['ok'] ? ($result['fixed'] ? 'FIXED' : 'OK') : 'DRIFT',
            ], $results)
        );

        foreach ($results as $result) {
            foreach (array_merge($result['chain_errors'], $result['mismatches']) as $problem) {
                $this->warn("[{$result['shop_name']}] {$problem}");
            }
        }

        $drifted = count(array_filter($results, fn (array $result) => ! $result['ok']));

        if ($drifted > 0) {
            $this->error("{$drifted} vendor wallet(s) out of sync. Re-run with --fix to trust the ledger.");
        } else {
            $this->info('All wallets reconcile with the ledger.');
        }
    }
}
