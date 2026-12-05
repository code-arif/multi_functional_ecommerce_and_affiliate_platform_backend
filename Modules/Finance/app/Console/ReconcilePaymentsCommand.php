<?php

namespace Modules\Finance\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Modules\Finance\Services\PaymentReconciliationService;

class ReconcilePaymentsCommand extends Command
{
    protected $signature = 'finance:reconcile
        {--provider=sslcommerz : Gateway code to reconcile}
        {--date= : Settlement date (YYYY-MM-DD), defaults to yesterday}
        {--file= : Path to a settlement export}
        {--dir= : Directory holding {provider}-YYYYMMDD.csv (defaults to storage/app/settlements)}
        {--json : Emit machine-readable output}';

    protected $description = 'Reconcile a provider settlement report against recorded payments and store every disagreement.';

    public function handle(PaymentReconciliationService $reconciliation): int
    {
        $provider = (string) $this->option('provider');

        try {
            $date = $this->option('date')
                ? CarbonImmutable::createFromFormat('Y-m-d', (string) $this->option('date'))
                : CarbonImmutable::yesterday();
        } catch (\Throwable) {
            $date = null;
        }

        if (! $date) {
            $this->error('--date must look like 2026-12-05.');

            return self::FAILURE;
        }

        [$path, $explicit] = $this->resolveFile($provider, $date);

        if ($path === null) {
            // The nightly schedule runs whether or not a file was dropped; a
            // missing export is "nothing to reconcile", not a failure. An
            // explicit --file that does not exist is a mistake worth failing on.
            if ($explicit) {
                $this->error("Settlement file not found: {$this->option('file')}");

                return self::FAILURE;
            }

            $this->line("No settlement export for {$provider} on {$date->toDateString()} — nothing to reconcile.");

            return self::SUCCESS;
        }

        try {
            $rows = $reconciliation->parseCsv($path);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $run = $reconciliation->reconcile($provider, $date, $rows, 'csv', basename($path));

        if ($this->option('json')) {
            $this->line(json_encode([
                'run'        => $run->uuid,
                'provider'   => $run->provider,
                'settled_on' => $run->settled_on->toDateString(),
                'status'     => $run->status,
                'matched'    => $run->matched_rows,
                'mismatches' => $run->mismatches->map(fn ($mismatch) => [
                    'type'                    => $mismatch->type,
                    'provider_transaction_id' => $mismatch->provider_transaction_id,
                    'provider_amount'         => $mismatch->provider_amount,
                    'app_amount'              => $mismatch->app_amount,
                ])->all(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $run->isBalanced() ? self::SUCCESS : self::FAILURE;
        }

        $this->line(sprintf(
            '%s on %s: %d settled row(s), %d paid payment(s), %d matched, %d mismatch(es).',
            $provider,
            $run->settled_on->toDateString(),
            $run->provider_rows,
            $run->app_rows,
            $run->matched_rows,
            $run->mismatch_count,
        ));

        if ($run->isBalanced()) {
            $this->info('Settlement reconciles with recorded payments.');
            $this->line("Run: {$run->uuid}");

            return self::SUCCESS;
        }

        $this->table(
            ['Type', 'Provider transaction', 'Provider amount', 'Our amount'],
            $run->mismatches->map(fn ($mismatch) => [
                $mismatch->type,
                $mismatch->provider_transaction_id ?? '—',
                $mismatch->provider_amount ?? '—',
                $mismatch->app_amount ?? '—',
            ])->all(),
        );

        $this->warn("{$run->mismatch_count} mismatch(es) need finance review. Run: {$run->uuid}");

        return self::FAILURE;
    }

    /**
     * @return array{0: string|null, 1: bool} path and whether it was passed explicitly
     */
    private function resolveFile(string $provider, CarbonImmutable $date): array
    {
        if ($file = $this->option('file')) {
            $path = (string) $file;

            return [is_file($path) ? $path : null, true];
        }

        $directory = (string) ($this->option('dir') ?: storage_path('app/settlements'));
        $candidate = rtrim($directory, '/') . '/' . $provider . '-' . $date->format('Ymd') . '.csv';

        return [is_file($candidate) ? $candidate : null, false];
    }
}
