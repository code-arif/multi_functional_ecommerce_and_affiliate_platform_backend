<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Services\BackupService;

class VerifyBackupCommand extends Command
{
    protected $signature = 'backups:verify
        {--manifest= : Verify this manifest instead of the newest one}
        {--offsite : Download the newest sealed copy from object storage and verify that}
        {--restore : Import a MySQL dump into BACKUP_VERIFY_DATABASE and compare row counts}
        {--keep-scratch : Keep the scratch database the drill imported into}';

    protected $description = 'Prove a backup is restorable: checksum, full gzip read, then a real restore drill.';

    public function handle(BackupService $backups): int
    {
        $result = $this->option('offsite')
            ? $backups->verifyOffsite(
                $this->option('manifest') ?: null,
                (bool) $this->option('restore'),
                (bool) $this->option('keep-scratch'),
            )
            : $backups->verify(
                $this->option('manifest') ?: null,
                (bool) $this->option('restore'),
                (bool) $this->option('keep-scratch'),
            );

        foreach ($result['checks'] as $check) {
            $this->line(sprintf('[%s] %s: %s', $check['ok'] ? 'ok' : 'FAIL', $check['check'], $check['detail']));
        }

        if (! $result['ok']) {
            $this->error('Backup verification failed.');

            return self::FAILURE;
        }

        $this->info(sprintf('Backup verified with a %s drill.', $result['drill']));

        return self::SUCCESS;
    }
}
