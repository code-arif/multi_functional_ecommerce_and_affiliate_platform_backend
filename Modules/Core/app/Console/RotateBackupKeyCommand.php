<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Services\BackupService;
use Throwable;

class RotateBackupKeyCommand extends Command
{
    protected $signature = 'backups:rotate-key
        {--manifest= : Rotate only this off-site manifest instead of every retained copy}
        {--dry-run : Report what would be re-sealed without writing anything}';

    protected $description = 'Re-seal the retained off-site backups under the current BACKUP_ENCRYPTION_KEY.';

    public function handle(BackupService $backups): int
    {
        $previous = trim((string) config('ecommerce.backups.offsite.previous_key', ''));

        if ($previous === '') {
            $this->error('Set BACKUP_ENCRYPTION_KEY_PREVIOUS to the key the existing copies were sealed with, and put the new key in BACKUP_ENCRYPTION_KEY.');

            return self::FAILURE;
        }

        try {
            $result = $backups->rotateKey(
                $previous,
                (bool) $this->option('dry-run'),
                $this->option('manifest') ?: null,
            );
        } catch (Throwable $e) {
            $this->error('Key rotation failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['objects'] as $entry) {
            $this->line(sprintf('[%s] %s: %s', $entry['status'], $entry['object'], $entry['detail']));
        }

        $this->line(sprintf(
            $this->option('dry-run') ? '%d would be re-sealed, %d already current, %d failed.' : '%d re-sealed, %d already current, %d failed.',
            $result['rotated'],
            $result['already'],
            $result['failed'],
        ));

        if ($result['failed'] > 0) {
            $this->error('Some copies could not be rotated. They are still readable with the previous key, so keep it and run the command again.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        $this->info('Every retained copy now opens with the current key. Remove BACKUP_ENCRYPTION_KEY_PREVIOUS from the environment.');

        return self::SUCCESS;
    }
}
