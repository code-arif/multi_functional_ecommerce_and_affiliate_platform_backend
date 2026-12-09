<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Services\BackupService;
use Throwable;

class BackupDatabaseCommand extends Command
{
    protected $signature = 'backups:create
        {--keep= : Keep this many backups instead of the configured number}
        {--no-prune : Write the backup and leave older ones in place}
        {--no-offsite : Do not ship this backup to the configured object storage disk}';

    protected $description = 'Write a compressed database backup with a manifest, then apply retention.';

    public function handle(BackupService $backups): int
    {
        if (! config('ecommerce.backups.enabled', true)) {
            $this->warn('Backups are disabled (BACKUPS_ENABLED=false).');

            return self::SUCCESS;
        }

        try {
            $manifest = $backups->create(! $this->option('no-offsite'));
        } catch (Throwable $e) {
            $this->error('Backup failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Backup written: %s (%s, %d table(s), sha256 %s).',
            $manifest['manifest'],
            $this->humanBytes((int) $manifest['bytes']),
            count((array) $manifest['tables']),
            substr((string) $manifest['sha256'], 0, 12),
        ));

        if (isset($manifest['offsite'])) {
            $offsite = (array) $manifest['offsite'];

            $this->info(sprintf(
                'Shipped to %s:%s (sealed with %s).',
                $offsite['disk'],
                $offsite['object'],
                $offsite['encryption']['cipher'],
            ));
        } elseif ($backups->offsiteEnabled()) {
            $this->line('Off-site shipping skipped (--no-offsite).');
        }

        if ($this->option('no-prune')) {
            return self::SUCCESS;
        }

        $keep = $this->option('keep') === null ? null : max(1, (int) $this->option('keep'));
        $pruned = $backups->prune($keep);

        $this->line(sprintf(
            'Retention: %d backup(s) kept, %d removed%s.',
            $pruned['kept'],
            count($pruned['deleted']),
            $pruned['offsite_deleted'] === [] ? '' : sprintf(', %d off-site object(s) deleted', count($pruned['offsite_deleted'])),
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

        return round($bytes / 1048576, 1) . ' MB';
    }
}
