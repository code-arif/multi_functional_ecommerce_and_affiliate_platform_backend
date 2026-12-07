<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Services\OperationsMetricsService;

class SnapshotMetricsCommand extends Command
{
    protected $signature = 'metrics:snapshot {--fresh-cache : Recompute instead of reading the cached summary}';

    protected $description = 'Freeze today\'s operations metrics into operations_snapshots';

    public function handle(OperationsMetricsService $metrics): int
    {
        if ($this->option('fresh-cache')) {
            $metrics->current(true);
        }

        $snapshot = $metrics->snapshot();

        $this->info(sprintf(
            'Snapshot for %s stored (GMV %s, refund rate %s%%).',
            $snapshot->captured_on->toDateString(),
            number_format((float) ($snapshot->metrics['gmv'] ?? 0), 2),
            (string) ($snapshot->metrics['refund_rate'] ?? 0),
        ));

        return self::SUCCESS;
    }
}
