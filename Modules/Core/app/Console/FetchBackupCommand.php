<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Services\BackupService;

class FetchBackupCommand extends Command
{
    protected $signature = 'backups:fetch
        {--list : List the manifests shipped off-site instead of fetching one}
        {--manifest= : Fetch this off-site manifest instead of the newest one}
        {--to= : Write the decrypted dump here instead of <backup path>/restore}';

    protected $description = 'Download the sealed off-site backup, decrypt it, and print how to restore it.';

    public function handle(BackupService $backups): int
    {
        if ($this->option('list')) {
            return $this->listOffsite($backups);
        }

        $pull = $backups->pullOffsite($this->option('manifest') ?: null);

        foreach ($pull['checks'] as $check) {
            $this->line(sprintf('[%s] %s: %s', $check['ok'] ? 'ok' : 'FAIL', $check['check'], $check['detail']));
        }

        if (! $pull['ok'] || $pull['file'] === null || $pull['manifest'] === null) {
            $this->error('Nothing was fetched from off-site storage.');

            return self::FAILURE;
        }

        $base = preg_replace('/\.sql\.gz\.enc$/', '', basename((string) $pull['object']))
            ?: basename((string) $pull['object']);

        $destination = (string) ($this->option('to') ?: $backups->directory().'/restore/'.$base.'.sql.gz');
        $directory = dirname($destination);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            $this->error("Cannot create the directory {$directory}.");

            return self::FAILURE;
        }

        // pullOffsite wrote the plaintext to a temporary file; move it, so a
        // large dump is never held in memory twice.
        if ($pull['temporary'] && ! @rename($pull['file'], $destination)) {
            if (! @copy($pull['file'], $destination)) {
                $this->error("Cannot write the decrypted dump to {$destination}.");

                return self::FAILURE;
            }

            @unlink($pull['file']);
        }

        $manifest = $pull['manifest'];
        $digest = (string) hash_file('sha256', $destination);

        if (! hash_equals((string) ($manifest['sha256'] ?? ''), $digest)) {
            $this->error("The decrypted dump does not match the manifest checksum ({$digest}).");

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Fetched %s to %s (%d table(s), sha256 %s).',
            (string) $pull['object'],
            $destination,
            count((array) ($manifest['tables'] ?? [])),
            substr($digest, 0, 12),
        ));

        $this->line($this->restoreHint((string) ($manifest['driver'] ?? ''), $destination, (string) ($manifest['database'] ?? 'database')));

        return self::SUCCESS;
    }

    private function listOffsite(BackupService $backups): int
    {
        $disk = $backups->offsiteDisk();

        if ($disk === null) {
            $this->error('No off-site disk is configured (BACKUP_OFFSITE_DISK).');

            return self::FAILURE;
        }

        $manifests = $backups->offsiteManifests();

        if ($manifests === []) {
            $this->warn("No backup manifest has been shipped to {$disk}.");

            return self::FAILURE;
        }

        foreach ($manifests as $manifest) {
            $decoded = json_decode((string) Storage::disk($disk)->get($manifest), true);

            $this->line(sprintf(
                '%s  %s  %s  %d table(s)',
                (string) ($decoded['created_at'] ?? 'unknown'),
                $manifest,
                (string) ($decoded['database'] ?? 'unknown'),
                count((array) ($decoded['tables'] ?? [])),
            ));
        }

        return self::SUCCESS;
    }

    private function restoreHint(string $driver, string $file, string $database): string
    {
        if ($driver === 'sqlite') {
            return "Restore it with: gunzip -c {$file} > {$database}.sqlite";
        }

        return "Restore it with: gunzip -c {$file} | mysql --host=<host> --user=<user> {$database}"
            .' — import into a scratch database first and compare row counts with the manifest.';
    }
}
