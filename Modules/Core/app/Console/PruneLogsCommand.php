<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Services\LogRetentionService;

class PruneLogsCommand extends Command
{
    protected $signature = 'logs:prune
        {--channel= : Only prune this logging channel}
        {--days= : Override the configured retention for every channel}
        {--dry-run : Report what would be removed without deleting anything}';

    protected $description = 'Delete rotated log files older than their channel retention (safe to re-run).';

    public function handle(LogRetentionService $retention): int
    {
        $channel = $this->option('channel');
        $days = $this->option('days') === null ? null : max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');

        $results = $retention->prune($channel ?: null, $days, $dryRun);

        if ($channel && ! array_key_exists($channel, $results)) {
            $this->error("No logging channel named '{$channel}' is configured.");

            return self::FAILURE;
        }

        $deleted = 0;
        $bytes = 0;
        $failed = [];

        foreach ($results as $name => $result) {
            $failed = array_merge($failed, $result['failed']);

            if (($result['deleted'] ?? 0) > 0) {
                $deleted += $result['deleted'];
                $bytes += $result['bytes'];

                $this->line(sprintf(
                    '%s: %s %d file(s), %s freed (retention %s day(s), %d kept).',
                    $name,
                    $dryRun ? 'would remove' : 'removed',
                    $result['deleted'],
                    $this->humanBytes($result['bytes']),
                    $result['retention'],
                    $result['kept'],
                ));

                continue;
            }

            // A channel with nothing to delete is only worth naming when asked
            // about, so a daily cron run stays quiet on a healthy disk.
            if ($channel || ($result['skipped'] ?? null) !== null) {
                $this->line(sprintf(
                    '%s: nothing removed%s.',
                    $name,
                    ($result['skipped'] ?? null) ? " ({$result['skipped']})" : " ({$result['kept']} file(s) kept)",
                ));
            }
        }

        if ($failed !== []) {
            foreach ($failed as $file) {
                $this->error('Could not delete ' . $file);
            }

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%s %d log file(s), %s freed.',
            $dryRun ? 'Would remove' : 'Removed',
            $deleted,
            $this->humanBytes($bytes),
        ));

        return self::SUCCESS;
    }

    private function humanBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return round($bytes / (1024 * 1024), 1) . ' MB';
    }
}
