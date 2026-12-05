<?php

namespace Modules\Finance\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Finance\Models\PaymentReconciliationMismatch as Mismatch;
use Modules\Finance\Models\PaymentReconciliationRun as Run;
use Modules\Payments\Models\Payment;

/**
 * T9 — compares the provider's settlement report with what this application
 * recorded, and stores every disagreement instead of printing it and moving on.
 *
 * A "matched" row means: the provider settled a transaction, we have a paid
 * payment with that transaction id for that day, the amounts agree to the cent
 * and the currencies are the same. Everything else becomes one mismatch row with
 * a type finance can work through.
 */
class PaymentReconciliationService
{
    /** Amounts this close are the same money, rounded by the provider. */
    public const AMOUNT_TOLERANCE = 0.01;

    private const TRANSACTION_HEADERS = [
        'transaction_id', 'tran_id', 'bank_tran_id', 'reference', 'gw_transaction_id', 'provider_transaction_id',
    ];

    private const AMOUNT_HEADERS = ['amount', 'settled_amount', 'total_amount', 'order_amount', 'gross_amount'];

    private const CURRENCY_HEADERS = ['currency', 'currency_type', 'currency_code'];

    /**
     * Read a settlement export into the normalised rows reconcile() expects.
     *
     * @return array<int, array{transaction_id: string, amount: float|null, currency: string|null}>
     *
     * @throws InvalidArgumentException when the file is unreadable or lacks a transaction column
     */
    public function parseCsv(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Settlement file is not readable: {$path}");
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new InvalidArgumentException("Settlement file could not be opened: {$path}");
        }

        try {
            $header = fgetcsv($handle);

            if (! is_array($header) || $header === [null]) {
                throw new InvalidArgumentException('Settlement file is empty.');
            }

            $index = $this->headerIndex($header);

            if ($index['transaction'] === null) {
                throw new InvalidArgumentException(
                    'Settlement file has no transaction id column (expected one of: '
                    . implode(', ', self::TRANSACTION_HEADERS) . ').'
                );
            }

            $rows = [];

            while (($line = fgetcsv($handle)) !== false) {
                if ($line === [null] || $line === []) {
                    continue;
                }

                $transactionId = trim((string) ($line[$index['transaction']] ?? ''));

                if ($transactionId === '') {
                    continue;
                }

                $rawAmount = $index['amount'] !== null ? ($line[$index['amount']] ?? null) : null;
                $amount = is_numeric($rawAmount) ? round((float) $rawAmount, 2) : null;

                $currency = $index['currency'] !== null
                    ? trim((string) ($line[$index['currency']] ?? ''))
                    : '';

                $rows[] = [
                    'transaction_id' => $transactionId,
                    'amount'         => $amount,
                    'currency'       => $currency !== '' ? strtoupper($currency) : null,
                ];
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Reconcile one provider's report for one settlement day.
     *
     * @param  array<int, array{transaction_id: string, amount: float|string|null, currency?: string|null}>  $providerRows
     */
    public function reconcile(
        string $provider,
        CarbonInterface $settledOn,
        array $providerRows,
        string $source = 'csv',
        ?string $fileName = null,
        ?int $runBy = null,
    ): Run {
        $startedAt = now();

        $run = Run::create([
            'provider'    => $provider,
            'settled_on'  => $settledOn->toDateString(),
            'source'      => $source,
            'file_name'   => $fileName,
            'status'      => Run::STATUS_BALANCED,
            'run_by'      => $runBy,
            'started_at'  => $startedAt,
        ]);

        try {
            $appPayments = $this->appPaymentsFor($provider, $settledOn);
            $mismatches = $this->compare($providerRows, $appPayments);

            return DB::transaction(function () use ($run, $providerRows, $appPayments, $mismatches) {
                foreach ($mismatches as $mismatch) {
                    $run->mismatches()->create($mismatch);
                }

                $matched = count($appPayments) - $this->countType($mismatches, [
                    Mismatch::TYPE_MISSING_AT_PROVIDER,
                    Mismatch::TYPE_AMOUNT_MISMATCH,
                    Mismatch::TYPE_CURRENCY_MISMATCH,
                ]);

                $run->update([
                    'provider_rows'  => count($providerRows),
                    'app_rows'       => count($appPayments),
                    'matched_rows'   => max(0, $matched),
                    'mismatch_count' => count($mismatches),
                    'status'         => $mismatches === [] ? Run::STATUS_BALANCED : Run::STATUS_MISMATCHED,
                    'finished_at'    => now(),
                ]);

                return $run->fresh('mismatches');
            });
        } catch (\Throwable $e) {
            $run->update([
                'status'      => Run::STATUS_FAILED,
                'error'       => $e->getMessage(),
                'finished_at' => now(),
            ]);

            throw $e;
        }
    }

    /**
     * Paid payments for the provider on the settlement day, keyed by their
     * provider transaction id.
     *
     * @return array<string, Payment>
     */
    private function appPaymentsFor(string $provider, CarbonInterface $settledOn): array
    {
        return Payment::query()
            ->where('gateway', $provider)
            ->whereIn('payment_status', ['paid', 'partially_refunded', 'refunded'])
            ->whereNotNull('transaction_id')
            ->whereDate('paid_at', $settledOn->toDateString())
            ->get()
            ->keyBy(fn (Payment $payment) => (string) $payment->transaction_id)
            ->all();
    }

    /**
     * @param  array<int, array{transaction_id: string, amount: float|string|null, currency?: string|null}>  $providerRows
     * @param  array<string, Payment>  $appPayments
     * @return array<int, array<string, mixed>>
     */
    private function compare(array $providerRows, array $appPayments): array
    {
        $mismatches = [];
        $seen = [];

        foreach ($providerRows as $row) {
            $transactionId = (string) $row['transaction_id'];
            $providerAmount = $row['amount'] === null ? null : round((float) $row['amount'], 2);
            $providerCurrency = isset($row['currency']) ? strtoupper((string) $row['currency']) : null;

            if (isset($seen[$transactionId])) {
                $mismatches[] = [
                    'type'                    => Mismatch::TYPE_DUPLICATE_PROVIDER_ROW,
                    'provider_transaction_id' => $transactionId,
                    'provider_amount'         => $providerAmount,
                    'provider_currency'       => $providerCurrency,
                    'details'                 => ['occurrences' => $seen[$transactionId] + 1],
                ];
                $seen[$transactionId]++;

                continue;
            }

            $seen[$transactionId] = 1;
            $payment = $appPayments[$transactionId] ?? null;

            if (! $payment) {
                $mismatches[] = [
                    'type'                    => Mismatch::TYPE_MISSING_IN_APP,
                    'provider_transaction_id' => $transactionId,
                    'provider_amount'         => $providerAmount,
                    'provider_currency'       => $providerCurrency,
                ];

                continue;
            }

            if ($providerCurrency !== null && $payment->currency !== null
                && strtoupper((string) $payment->currency) !== $providerCurrency) {
                $mismatches[] = [
                    'type'                    => Mismatch::TYPE_CURRENCY_MISMATCH,
                    'provider_transaction_id' => $transactionId,
                    'payment_id'              => $payment->id,
                    'provider_amount'         => $providerAmount,
                    'app_amount'              => round((float) $payment->amount, 2),
                    'provider_currency'       => $providerCurrency,
                    'app_currency'            => strtoupper((string) $payment->currency),
                ];
            }

            $appAmount = round((float) $payment->amount, 2);

            if ($providerAmount === null || abs($providerAmount - $appAmount) > self::AMOUNT_TOLERANCE) {
                $mismatches[] = [
                    'type'                    => Mismatch::TYPE_AMOUNT_MISMATCH,
                    'provider_transaction_id' => $transactionId,
                    'payment_id'              => $payment->id,
                    'provider_amount'         => $providerAmount,
                    'app_amount'              => $appAmount,
                    'provider_currency'       => $providerCurrency,
                    'app_currency'            => $payment->currency !== null ? strtoupper((string) $payment->currency) : null,
                    'details'                 => ['difference' => $providerAmount === null ? null : round($providerAmount - $appAmount, 2)],
                ];
            }
        }

        foreach ($appPayments as $transactionId => $payment) {
            if (isset($seen[(string) $transactionId])) {
                continue;
            }

            $mismatches[] = [
                'type'                    => Mismatch::TYPE_MISSING_AT_PROVIDER,
                'provider_transaction_id' => (string) $transactionId,
                'payment_id'              => $payment->id,
                'app_amount'              => round((float) $payment->amount, 2),
                'app_currency'            => $payment->currency !== null ? strtoupper((string) $payment->currency) : null,
            ];
        }

        return $mismatches;
    }

    /**
     * @param  array<int, array<string, mixed>>  $mismatches
     * @param  array<int, string>  $types
     */
    private function countType(array $mismatches, array $types): int
    {
        return count(array_filter($mismatches, fn (array $row) => in_array($row['type'], $types, true)));
    }

    /**
     * @param  array<int, string|null>  $header
     * @return array{transaction: int|null, amount: int|null, currency: int|null}
     */
    private function headerIndex(array $header): array
    {
        $normalised = [];

        foreach ($header as $position => $column) {
            $key = strtolower(trim((string) $column));
            $key = ltrim($key, "\xEF\xBB\xBF");
            if ($key !== '' && ! array_key_exists($key, $normalised)) {
                $normalised[$key] = $position;
            }
        }

        $find = static function (array $candidates) use ($normalised): ?int {
            foreach ($candidates as $candidate) {
                if (array_key_exists($candidate, $normalised)) {
                    return $normalised[$candidate];
                }
            }

            return null;
        };

        return [
            'transaction' => $find(self::TRANSACTION_HEADERS),
            'amount'      => $find(self::AMOUNT_HEADERS),
            'currency'    => $find(self::CURRENCY_HEADERS),
        ];
    }
}
