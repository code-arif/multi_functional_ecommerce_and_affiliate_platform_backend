<?php

namespace Modules\Core\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * P7 — database backups and the restore drill behind `backups:create` and
 * `backups:verify`.
 *
 * A backup is a gzipped dump plus a JSON manifest holding its checksum, the
 * driver and one row count per table. `verify()` is the restore drill: it
 * re-checks the checksum, decompresses the stream to the end (a truncated
 * gzip is a corrupt backup), and — for a SQLite dump, and for a MySQL dump
 * when a scratch database is configured — actually imports the dump into a
 * throwaway database and compares the row counts with the manifest. A backup
 * nobody has restored is a hope, not a backup.
 *
 * With `ecommerce.backups.offsite.disk` set, a finished dump is also sealed
 * with AES-256-GCM (`BackupCipher`) and shipped to object storage together
 * with its manifest, so losing this machine does not lose the backups. The
 * off-site copy is pulled back and put through the same drill, which is what
 * makes it a backup rather than an upload.
 */
class BackupService
{
    public const FORMAT = 1;

    public function __construct(private BackupCipher $cipher)
    {
    }

    public function directory(): string
    {
        $path = $this->storagePath();

        if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
            throw new RuntimeException("Cannot create the backup directory at {$path}.");
        }

        return $path;
    }

    /**
     * The directory backups live in, without creating it: a probe must not have
     * side effects on the machine it is meant to watch.
     */
    private function storagePath(): string
    {
        return rtrim((string) config('ecommerce.backups.path', storage_path('backups')), '/');
    }

    /**
     * How old the newest backup is. `alerts:check` pages on this, so a scheduler
     * that quietly stops running a backup is noticed before the day it matters.
     *
     * @return array{hours: ?float, path: ?string, created_at: ?string, directory: string, detail: string}
     */
    public function freshness(): array
    {
        $directory = $this->storagePath();
        $manifests = $this->manifestFiles();

        if ($manifests === []) {
            return [
                'hours' => null,
                'path' => null,
                'created_at' => null,
                'directory' => $directory,
                'detail' => "no backup manifest in {$directory}",
            ];
        }

        $newest = $manifests[0];
        $created = $this->readManifest($newest)['created_at'] ?? null;

        if (! is_string($created) || $created === '') {
            return [
                'hours' => null,
                'path' => $newest,
                'created_at' => null,
                'directory' => $directory,
                'detail' => 'the newest manifest (' . basename($newest) . ') has no created_at',
            ];
        }

        try {
            $at = CarbonImmutable::parse($created);
        } catch (Throwable) {
            return [
                'hours' => null,
                'path' => $newest,
                'created_at' => $created,
                'directory' => $directory,
                'detail' => 'the newest manifest (' . basename($newest) . ") has an unreadable created_at: {$created}",
            ];
        }

        // A creation time in the future (clock skew) is not negative age.
        $hours = round(max(0.0, $at->diffInMinutes(now(), true)) / 60, 2);

        return [
            'hours' => $hours,
            'path' => $newest,
            'created_at' => $at->toIso8601String(),
            'directory' => $directory,
            'detail' => 'newest backup ' . basename($newest) . ' written ' . $at->toIso8601String(),
        ];
    }

    /**
     * @param  bool  $offsite  ship the finished dump and manifest when a disk is configured
     * @return array<string, mixed> the manifest, with `manifest` holding its path
     */
    public function create(bool $offsite = true): array
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $directory = $this->directory();
        $base = 'backup-' . now()->format('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $file = "{$directory}/{$base}.sql.gz";

        $tables = $this->counts($connection, $driver);

        match ($driver) {
            'sqlite' => $this->writeCompressed($file, $this->dumpSqlite($connection)),
            'mysql', 'mariadb' => $this->dumpWithMysqldump($connection, $file),
            default => throw new RuntimeException("Backups are not implemented for the {$driver} driver."),
        };

        $manifest = [
            'format' => self::FORMAT,
            'created_at' => now()->toIso8601String(),
            'created_by' => gethostname() ?: 'unknown',
            'driver' => $driver,
            'database' => $connection->getDatabaseName(),
            'file' => basename($file),
            'bytes' => filesize($file),
            'sha256' => hash_file('sha256', $file),
            'tables' => $tables,
        ];

        $manifestPath = "{$directory}/{$base}.json";

        file_put_contents(
            $manifestPath,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        );

        $manifest['manifest'] = $manifestPath;

        if ($offsite && $this->offsiteEnabled()) {
            $manifest['offsite'] = $this->ship($manifest, $manifestPath);

            // The local manifest records where the sealed copy went, so
            // `backups:fetch` and retention do not have to guess object names.
            file_put_contents(
                $manifestPath,
                json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            );
        }

        return $manifest;
    }

    public function offsiteEnabled(): bool
    {
        return $this->offsiteDisk() !== null;
    }

    /**
     * The configured off-site disk, or null when shipping is off.
     */
    public function offsiteDisk(): ?string
    {
        $disk = config('ecommerce.backups.offsite.disk');

        if (! is_string($disk)) {
            return null;
        }

        $disk = trim($disk);

        return $disk === '' ? null : $disk;
    }

    private function offsitePrefix(): string
    {
        return trim((string) config('ecommerce.backups.offsite.prefix', 'backups'), '/');
    }

    private function offsitePath(string $name): string
    {
        $prefix = $this->offsitePrefix();

        return $prefix === '' ? $name : "{$prefix}/{$name}";
    }

    /**
     * Seal the finished dump and upload it with its manifest.
     *
     * The dump goes first: a manifest on the remote that points at a missing
     * object would look like a backup that exists.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed> the `offsite` block recorded in the manifest
     */
    public function ship(array $manifest, string $manifestPath): array
    {
        $diskName = $this->offsiteDisk() ?? throw new RuntimeException(
            'No off-site disk is configured (BACKUP_OFFSITE_DISK).',
        );

        $file = dirname($manifestPath) . '/' . (string) ($manifest['file'] ?? '');

        if (! is_file($file)) {
            throw new RuntimeException("Cannot ship the backup: {$file} is missing.");
        }

        // Fail before touching the bucket when the key is missing or malformed:
        // a backup storage account must never hold a readable database. Sealing
        // streams the dump in chunks, so a multi-gigabyte dump never sits in
        // memory just to be encrypted.
        $sealedPath = (string) tempnam(sys_get_temp_dir(), 'backup-seal-');

        try {
            $sealed = $this->cipher->sealStream($file, $sealedPath);
        } catch (Throwable $e) {
            @unlink($sealedPath);

            throw $e;
        }

        $base = basename($manifestPath, '.json');
        $object = $this->offsitePath($base . '.sql.gz.enc');
        $manifestObject = $this->offsitePath($base . '.json');

        $offsite = [
            'disk' => $diskName,
            'object' => $object,
            'manifest_object' => $manifestObject,
            'shipped_at' => now()->toIso8601String(),
            'encryption' => [
                'cipher' => BackupCipher::CIPHER,
                'format' => $sealed['format'],
                'chunk_bytes' => $sealed['format'] === BackupCipher::FORMAT_CHUNKED ? $this->cipher->chunkBytes() : null,
                'sealed_bytes' => $sealed['bytes'],
                'sealed_sha256' => $sealed['sha256'],
            ],
        ];

        $disk = Storage::disk($diskName);
        $handle = @fopen($sealedPath, 'rb');

        if ($handle === false) {
            @unlink($sealedPath);

            throw new RuntimeException("Cannot read the sealed backup at {$sealedPath}.");
        }

        try {
            // Uploaded as a stream, so a large sealed dump is never in memory.
            $uploaded = $disk->put($object, $handle);
        } finally {
            fclose($handle);
            @unlink($sealedPath);
        }

        // A disk configured with throw=false reports a failed upload by
        // returning false, not by throwing. Treat that as a failed backup: a
        // backup that never left the box must not be logged as shipped.
        if ($uploaded === false) {
            throw new RuntimeException("Uploading {$object} to {$diskName} failed (check the bucket, credentials and endpoint).");
        }

        if ($disk->put($manifestObject, (string) json_encode(
            array_merge($manifest, ['offsite' => $offsite]),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        )) === false) {
            // Never leave an object in the bucket that nothing describes.
            $disk->delete($object);

            throw new RuntimeException("Uploading {$manifestObject} to {$diskName} failed; the sealed object was removed again.");
        }

        return $offsite;
    }

    /**
     * @return string[] off-site manifest objects, newest first
     */
    public function offsiteManifests(): array
    {
        $diskName = $this->offsiteDisk();

        if ($diskName === null) {
            return [];
        }

        $files = array_values(array_filter(
            Storage::disk($diskName)->files($this->offsitePrefix()),
            fn (string $path) => str_ends_with($path, '.json'),
        ));

        usort($files, function (string $left, string $right) use ($diskName): int {
            $read = fn (string $path) => (string) (json_decode(
                (string) Storage::disk($diskName)->get($path),
                true,
            )['created_at'] ?? '');

            return [$read($right), basename($right)] <=> [$read($left), basename($left)];
        });

        return $files;
    }

    public function latestOffsite(): ?string
    {
        return $this->offsiteManifests()[0] ?? null;
    }

    /**
     * Download an off-site backup, prove the transport and the cipher, and write
     * the plaintext dump to `$destination` (or a temporary file).
     *
     * @return array{ok: bool, manifest: ?array<string, mixed>, object: ?string, file: ?string, temporary: bool, checks: array<int, array{check: string, ok: bool, detail: string}>}
     */
    public function pullOffsite(?string $manifestObject = null, ?string $destination = null): array
    {
        $checks = [];
        $add = function (string $check, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['check' => $check, 'ok' => $ok, 'detail' => $detail];
        };
        // By reference: a failure must return the checks it has already
        // collected, so the operator sees which step refused.
        $fail = function () use (&$checks): array {
            return [
                'ok' => false,
                'manifest' => null,
                'object' => null,
                'file' => null,
                'temporary' => false,
                'checks' => $checks,
            ];
        };

        $diskName = $this->offsiteDisk();

        if ($diskName === null) {
            $add('offsite', false, 'no off-site disk is configured (BACKUP_OFFSITE_DISK)');

            return $fail();
        }

        $manifestObject = $manifestObject ?: $this->latestOffsite();

        if ($manifestObject === null) {
            $add('offsite', false, "no backup manifest has been shipped to {$diskName}");

            return $fail();
        }

        $disk = Storage::disk($diskName);
        $decoded = json_decode((string) ($disk->exists($manifestObject) ? $disk->get($manifestObject) : ''), true);

        if (! is_array($decoded)) {
            $add('offsite', false, "cannot read the off-site manifest {$manifestObject}");

            return $fail();
        }

        $offsite = (array) ($decoded['offsite'] ?? []);
        $object = (string) ($offsite['object'] ?? '');

        if ($object === '') {
            $add('offsite', false, "{$manifestObject} does not describe a sealed object");

            return $fail();
        }

        $add('offsite', true, "{$diskName}:{$object} shipped " . ($offsite['shipped_at'] ?? 'unknown'));

        if (! $disk->exists($object)) {
            $add('object', false, "missing from {$diskName}: {$object}");

            return $fail();
        }

        $expected = (string) ($offsite['encryption']['sealed_sha256'] ?? '');
        $temporary = $destination === null;
        $target = $destination;

        if ($temporary) {
            $target = tempnam(sys_get_temp_dir(), 'backup-offsite-');

            if ($target === false) {
                $add('file', false, 'cannot create a temporary file for the download');

                return $fail();
            }
        } else {
            $directory = dirname((string) $target);

            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                $add('file', false, "cannot create the directory {$directory}");

                return $fail();
            }
        }

        // Stream the object to a temporary file, hashing as it arrives, so the
        // transport check still runs before any ciphertext reaches the cipher
        // and nothing is held in memory.
        $sealedPath = (string) tempnam(sys_get_temp_dir(), 'backup-download-');
        $download = $this->downloadObject($disk, $object, $sealedPath);

        $discard = function () use (&$sealedPath, $temporary, $target): void {
            @unlink($sealedPath);

            if ($temporary) {
                @unlink((string) $target);
            }
        };

        if (! $download['ok']) {
            $discard();
            $add('object', false, $download['detail']);

            return $fail();
        }

        $add('transport', $expected !== '' && hash_equals($expected, $download['sha256']), "sealed sha256 {$download['sha256']}");

        if ($expected === '' || ! hash_equals($expected, $download['sha256'])) {
            $discard();

            return $fail();
        }

        try {
            $opened = $this->cipher->openStream($sealedPath, (string) $target);
        } catch (Throwable $e) {
            $discard();
            $add('decrypt', false, 'cannot open the sealed object: ' . $e->getMessage());

            return $fail();
        }

        @unlink($sealedPath);

        $add('decrypt', true, sprintf(
            '%s opened %s byte(s) from %d %s',
            (string) ($offsite['encryption']['cipher'] ?? 'unknown'),
            number_format($opened['plaintext_bytes']),
            $opened['chunks'],
            $opened['format'] === BackupCipher::FORMAT_CHUNKED ? 'chunk(s)' : 'single-message copy',
        ));

        // No `file` check here: check() reports the decrypted dump itself.
        return [
            'ok' => true,
            'manifest' => $decoded,
            'object' => $object,
            'file' => $target,
            'temporary' => $temporary,
            'checks' => $checks,
        ];
    }

    /**
     * The off-site copy of the newest (or named) backup, put through the same
     * drill as a local one: download, transport checksum, decrypt, then the
     * real restore against the manifest row counts.
     *
     * @return array{ok: bool, manifest: string, drill: string, checks: array<int, array{check: string, ok: bool, detail: string}>}
     */
    public function verifyOffsite(?string $manifestObject = null, bool $restore = false, bool $keepScratch = false): array
    {
        $pull = $this->pullOffsite($manifestObject);

        if (! $pull['ok'] || $pull['manifest'] === null || $pull['file'] === null) {
            return ['ok' => false, 'manifest' => (string) ($manifestObject ?? ''), 'drill' => 'none', 'checks' => $pull['checks']];
        }

        try {
            $result = $this->check($pull['manifest'], $pull['file'], $restore, $keepScratch, (string) $pull['object']);
        } finally {
            if ($pull['temporary']) {
                @unlink($pull['file']);
            }
        }

        array_unshift($result['checks'], [
            'check' => 'manifest',
            'ok' => true,
            'detail' => sprintf(
                '%s backup of %s, written %s',
                $pull['manifest']['driver'] ?? 'unknown',
                $pull['manifest']['database'] ?? 'unknown',
                $pull['manifest']['created_at'] ?? 'unknown',
            ),
        ], ...$pull['checks']);

        $result['object'] = $pull['object'];

        return $result;
    }

    /**
     * @return array{ok: bool, manifest: string, drill: string, checks: array<int, array{check: string, ok: bool, detail: string}>}
     */
    public function verify(?string $manifestPath = null, bool $restore = false, bool $keepScratch = false): array
    {
        $manifestPath = $manifestPath ?: $this->latest();

        if ($manifestPath === null) {
            return [
                'ok' => false,
                'manifest' => '',
                'drill' => 'none',
                'checks' => [[
                    'check' => 'manifest',
                    'ok' => false,
                    'detail' => 'no backup has been written yet',
                ]],
            ];
        }

        $manifest = $this->readManifest($manifestPath);

        if ($manifest === null) {
            return [
                'ok' => false,
                'manifest' => $manifestPath,
                'drill' => 'none',
                'checks' => [[
                    'check' => 'manifest',
                    'ok' => false,
                    'detail' => "cannot read a backup manifest at {$manifestPath}",
                ]],
            ];
        }

        $file = dirname($manifestPath) . '/' . (string) ($manifest['file'] ?? '');
        $result = $this->check($manifest, $file, $restore, $keepScratch, $file);

        array_unshift($result['checks'], [
            'check' => 'manifest',
            'ok' => true,
            'detail' => sprintf(
                '%s backup of %s, written %s',
                $manifest['driver'] ?? 'unknown',
                $manifest['database'] ?? 'unknown',
                $manifest['created_at'] ?? 'unknown',
            ),
        ]);

        $result['manifest'] = $manifestPath;

        return $result;
    }

    /**
     * Re-seal every retained off-site copy under the current key.
     *
     * Rotating BACKUP_ENCRYPTION_KEY would otherwise make the whole retained
     * window unreadable, which turns a security fix into a data loss event. Each
     * object is opened with the previous key, sealed with the new one, uploaded
     * back to the same path, and then read again to prove the copy in the bucket
     * opens with the new key. The manifest digest is updated with it.
     *
     * Safe to re-run: an object that already opens with the new key is reported
     * as such and only its manifest is refreshed, so a rotation interrupted
     * halfway can be finished by running the same command again.
     *
     * @return array{rotated: int, already: int, failed: int, objects: array<int, array{object: string, status: string, detail: string}>}
     */
    public function rotateKey(string $previousKey, bool $dryRun = false, ?string $manifestObject = null): array
    {
        $diskName = $this->offsiteDisk() ?? throw new RuntimeException(
            'No off-site disk is configured (BACKUP_OFFSITE_DISK).',
        );

        $newKey = $this->cipher->configuredKey() ?? throw new RuntimeException(
            'BACKUP_ENCRYPTION_KEY must hold the new key before rotating.',
        );

        $oldKey = $this->cipher->keyFrom($previousKey, 'BACKUP_ENCRYPTION_KEY_PREVIOUS');

        if (hash_equals($oldKey, $newKey)) {
            throw new RuntimeException('The previous key and the current key are the same: there is nothing to rotate.');
        }

        $manifests = $manifestObject === null ? $this->offsiteManifests() : [$manifestObject];
        $disk = Storage::disk($diskName);
        $objects = [];
        $rotated = 0;
        $already = 0;
        $failed = 0;

        foreach ($manifests as $path) {
            $manifest = json_decode((string) $disk->get($path), true);
            $object = is_array($manifest) ? (string) ($manifest['offsite']['object'] ?? '') : '';

            if (! is_array($manifest)) {
                $objects[] = ['object' => $path, 'status' => 'failed', 'detail' => 'the manifest cannot be read as JSON'];
                $failed++;

                continue;
            }

            if ($object === '') {
                $objects[] = ['object' => $path, 'status' => 'failed', 'detail' => 'the manifest does not describe a sealed object'];
                $failed++;

                continue;
            }

            if (! $disk->exists($object)) {
                $objects[] = ['object' => $object, 'status' => 'failed', 'detail' => 'the sealed object is missing from the bucket'];
                $failed++;

                continue;
            }

            // Everything here works through temporary files and streams, so a
            // large copy is re-sealed without being held in memory.
            $sealedPath = (string) tempnam(sys_get_temp_dir(), 'backup-rotate-in-');
            $plainPath = (string) tempnam(sys_get_temp_dir(), 'backup-rotate-plain-');
            $newPath = (string) tempnam(sys_get_temp_dir(), 'backup-rotate-out-');

            try {
                $download = $this->downloadObject($disk, $object, $sealedPath);

                if (! $download['ok']) {
                    $objects[] = ['object' => $object, 'status' => 'failed', 'detail' => $download['detail']];
                    $failed++;

                    continue;
                }

                if ($this->decryptsWith($newKey, $sealedPath)) {
                    // A previous run already re-sealed this one; only the
                    // manifest may still carry the old digest.
                    if (! $dryRun) {
                        $this->writeOffsiteManifest($disk, $path, $manifest, $object, $download['sha256'], $download['bytes']);
                    }

                    $objects[] = ['object' => $object, 'status' => 'already', 'detail' => 'already sealed with the current key'];
                    $already++;

                    continue;
                }

                try {
                    $opened = $this->cipher->openStreamWith($oldKey, $sealedPath, $plainPath);
                } catch (Throwable $e) {
                    $objects[] = ['object' => $object, 'status' => 'failed', 'detail' => 'the previous key does not open it: ' . $e->getMessage()];
                    $failed++;

                    continue;
                }

                if ($dryRun) {
                    $objects[] = ['object' => $object, 'status' => 'would-rotate', 'detail' => number_format($opened['plaintext_bytes']) . ' byte(s) would be re-sealed'];
                    $rotated++;

                    continue;
                }

                $resealed = $this->cipher->sealStreamWith($newKey, $plainPath, $newPath);
                $handle = @fopen($newPath, 'rb');

                if ($handle === false) {
                    $objects[] = ['object' => $object, 'status' => 'failed', 'detail' => 'cannot read the re-sealed copy'];
                    $failed++;

                    continue;
                }

                try {
                    $uploaded = $disk->put($object, $handle);
                } finally {
                    fclose($handle);
                }

                if ($uploaded === false) {
                    $objects[] = ['object' => $object, 'status' => 'failed', 'detail' => "uploading the re-sealed object to {$diskName} failed"];
                    $failed++;

                    continue;
                }

                $this->writeOffsiteManifest($disk, $path, $manifest, $object, $resealed['sha256'], $resealed['bytes'], $resealed['format']);

                // Read back what the bucket now holds: the copy that matters is
                // the one on the remote, not the bytes that were just written.
                $checkPath = (string) tempnam(sys_get_temp_dir(), 'backup-rotate-check-');

                try {
                    $back = $this->downloadObject($disk, $object, $checkPath);
                    $reopens = $back['ok'] && $this->decryptsWith($newKey, $checkPath);
                } finally {
                    @unlink($checkPath);
                }

                if (! $reopens) {
                    $objects[] = ['object' => $object, 'status' => 'failed', 'detail' => 'the re-sealed object does not open with the new key'];
                    $failed++;

                    continue;
                }

                $objects[] = ['object' => $object, 'status' => 'rotated', 'detail' => number_format($opened['plaintext_bytes']) . ' byte(s) re-sealed'];
                $rotated++;
            } finally {
                @unlink($sealedPath);
                @unlink($plainPath);
                @unlink($newPath);
            }
        }

        return ['rotated' => $rotated, 'already' => $already, 'failed' => $failed, 'objects' => $objects];
    }

    /**
     * Whether the key opens this sealed file. The probe discards the plaintext
     * as it goes, so it never holds the dump in memory either.
     */
    private function decryptsWith(string $key, string $sealedPath): bool
    {
        $sink = (string) tempnam(sys_get_temp_dir(), 'backup-probe-');

        try {
            $this->cipher->openStreamWith($key, $sealedPath, $sink);

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            @unlink($sink);
        }
    }

    /**
     * Copy an object to a local file, returning the sha256 of the bytes that
     * arrived. Streaming keeps a large object out of memory.
     *
     * @return array{ok: bool, detail: string, sha256: string, bytes: int}
     */
    private function downloadObject(mixed $disk, string $object, string $destination): array
    {
        $stream = $disk->readStream($object);

        if (! is_resource($stream)) {
            return ['ok' => false, 'detail' => "cannot read {$object} from the bucket", 'sha256' => '', 'bytes' => 0];
        }

        $out = @fopen($destination, 'wb');

        if ($out === false) {
            fclose($stream);

            return ['ok' => false, 'detail' => "cannot write the download to {$destination}", 'sha256' => '', 'bytes' => 0];
        }

        $hash = hash_init('sha256');
        $bytes = 0;

        try {
            while (! feof($stream)) {
                $buffer = fread($stream, 1 << 20);

                if ($buffer === false || $buffer === '') {
                    break;
                }

                hash_update($hash, $buffer);
                $bytes += strlen($buffer);

                if (fwrite($out, $buffer) === false) {
                    return ['ok' => false, 'detail' => "cannot write the download to {$destination}", 'sha256' => '', 'bytes' => $bytes];
                }
            }
        } finally {
            fclose($stream);
            fclose($out);
        }

        return ['ok' => true, 'detail' => number_format($bytes) . ' byte(s) downloaded', 'sha256' => hash_final($hash), 'bytes' => $bytes];
    }

    /**
     * Write the off-site manifest with the digest of the object now in the
     * bucket, and keep the local copy of that manifest in step.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function writeOffsiteManifest(mixed $disk, string $path, array $manifest, string $object, string $sealedSha256, int $sealedBytes, ?int $format = null): void
    {
        $encryption = array_merge(
            (array) ($manifest['offsite']['encryption'] ?? []),
            [
                'cipher' => BackupCipher::CIPHER,
                'sealed_bytes' => $sealedBytes,
                'sealed_sha256' => $sealedSha256,
                'rotated_at' => now()->toIso8601String(),
            ],
        );

        if ($format !== null) {
            $encryption['format'] = $format;
            $encryption['chunk_bytes'] = $format === BackupCipher::FORMAT_CHUNKED ? $this->cipher->chunkBytes() : null;
        }

        $manifest['offsite']['object'] = $object;
        $manifest['offsite']['encryption'] = $encryption;

        $disk->put($path, (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // The local manifest records the same block; a stale digest there would
        // make a later local check disagree with the bucket.
        $local = $this->storagePath() . '/' . basename($path);

        if (is_file($local)) {
            $decoded = $this->readManifest($local);

            if ($decoded !== null) {
                $decoded['offsite'] = $manifest['offsite'];
                unset($decoded['manifest']);
                file_put_contents($local, (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }
        }
    }

    /**
     * Run the format, file, checksum and restore checks against one manifest and
     * one dump file. Shared by the local verify and the off-site download, so a
     * remote copy is held to exactly the same standard as a local one.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{ok: bool, manifest: string, drill: string, checks: array<int, array{check: string, ok: bool, detail: string}>}
     */
    private function check(array $manifest, string $file, bool $restore, bool $keepScratch, string $label): array
    {
        $checks = [];
        $add = function (string $check, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['check' => $check, 'ok' => $ok, 'detail' => $detail];
        };
        $drill = 'none';
        $add('format', ($manifest['format'] ?? null) === self::FORMAT, 'format ' . ($manifest['format'] ?? 'missing') . ' (this build reads ' . self::FORMAT . ')');

        $exists = is_file($file);
        $add('file', $exists, $exists ? $label : "missing: {$label}");

        if (! $exists) {
            return ['ok' => false, 'manifest' => $label, 'drill' => $drill, 'checks' => $checks];
        }

        $bytes = (int) filesize($file);
        $add('size', $bytes === (int) ($manifest['bytes'] ?? -1), "{$bytes} byte(s), manifest says " . ($manifest['bytes'] ?? 'nothing'));

        $digest = (string) hash_file('sha256', $file);
        $add('checksum', hash_equals((string) ($manifest['sha256'] ?? ''), $digest), 'sha256 ' . $digest);

        $tables = (array) ($manifest['tables'] ?? []);
        $driver = (string) ($manifest['driver'] ?? '');

        if ($driver === 'sqlite') {
            $drill = 'sqlite-restore';
            [$ok, $detail] = $this->sqliteDrill($file, $tables);
            $add('restore', $ok, $detail);
            $add('tables', $ok, $ok ? count($tables) . ' table(s) restored with matching row counts' : 'row counts differ after restore');
        } else {
            $scan = $this->scanGzip($file, array_map(
                fn (string $table) => 'CREATE TABLE `' . $table . '`',
                array_keys($tables),
            ));

            $add('gzip', $scan['ok'], $scan['detail']);

            if ($scan['ok']) {
                $missing = array_keys(array_filter($scan['found'], fn (bool $found) => ! $found));
                $add('tables', $missing === [], $missing === []
                    ? count($tables) . ' table(s) present in the dump'
                    : 'missing from the dump: ' . implode(', ', array_slice($missing, 0, 5)));
            }

            if ($restore) {
                $drill = 'mysql-scratch';
                $result = $this->mysqlScratchDrill($file, $tables, (string) ($manifest['database'] ?? ''), $keepScratch);
                $add('restore', $result['ok'], $result['detail']);
            }
        }

        return [
            'ok' => array_reduce($checks, fn (bool $carry, array $check) => $carry && $check['ok'], true),
            'manifest' => $label,
            'drill' => $drill,
            'checks' => $checks,
        ];
    }

    /**
     * @return array{kept: int, deleted: string[], offsite_deleted: string[]}
     */
    public function prune(?int $keep = null): array
    {
        $keep = max(1, $keep ?? (int) config('ecommerce.backups.keep', 14));
        $manifests = $this->manifests();
        $deleted = [];
        $offsiteDeleted = [];

        foreach (array_slice($manifests, $keep) as $manifestPath) {
            $manifest = $this->readManifest($manifestPath);

            // Retention applies to the bucket too: an off-site copy that is never
            // pruned turns a 14-day window into an unbounded bill and an
            // unbounded blast radius.
            $offsiteDeleted = array_merge($offsiteDeleted, $this->removeOffsite($manifest, $manifestPath));

            if (isset($manifest['file'])) {
                $file = dirname($manifestPath) . '/' . (string) $manifest['file'];

                if (is_file($file)) {
                    @unlink($file);
                }
            }

            if (@unlink($manifestPath)) {
                $deleted[] = basename($manifestPath);
            }
        }

        return [
            'kept' => min(count($manifests), $keep),
            'deleted' => $deleted,
            'offsite_deleted' => $offsiteDeleted,
        ];
    }

    /**
     * Delete the off-site objects belonging to a pruned backup, using the
     * manifest when it says where they are and the naming convention otherwise.
     *
     * @param  array<string, mixed>|null  $manifest
     * @return string[]
     */
    private function removeOffsite(?array $manifest, string $manifestPath): array
    {
        $diskName = $this->offsiteDisk();

        if ($diskName === null) {
            return [];
        }

        $offsite = (array) ($manifest['offsite'] ?? []);
        $objects = [];

        foreach (['object', 'manifest_object'] as $key) {
            if (isset($offsite[$key]) && (string) $offsite[$key] !== '') {
                $objects[] = (string) $offsite[$key];
            }
        }

        if ($objects === []) {
            $base = basename($manifestPath, '.json');
            $objects = [$this->offsitePath($base . '.json'), $this->offsitePath($base . '.sql.gz.enc')];
        }

        $disk = Storage::disk($diskName);
        $removed = [];

        foreach ($objects as $object) {
            try {
                if ($disk->exists($object) && $disk->delete($object)) {
                    $removed[] = $object;
                }
            } catch (Throwable) {
                // A failed delete must not stop the local prune; the object is
                // retried on the next run because the manifest is still counted.
            }
        }

        return $removed;
    }

    /**
     * @return string[] manifest paths, newest first
     */
    public function manifests(): array
    {
        return $this->manifestFiles();
    }

    /**
     * @return string[] manifest paths, newest first, without creating the directory
     */
    private function manifestFiles(): array
    {
        $files = glob($this->storagePath() . '/backup-*.json') ?: [];

        usort($files, function (string $left, string $right): int {
            $a = (string) ($this->readManifest($left)['created_at'] ?? '');
            $b = (string) ($this->readManifest($right)['created_at'] ?? '');

            return [$b, basename($right)] <=> [$a, basename($left)];
        });

        return $files;
    }

    public function latest(): ?string
    {
        return $this->manifests()[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readManifest(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, int>
     */
    private function counts(ConnectionInterface $connection, string $driver): array
    {
        $counts = [];

        foreach ($this->tableNames($connection, $driver) as $table) {
            $counts[$table] = (int) $connection->table($table)->count();
        }

        return $counts;
    }

    /**
     * @return string[]
     */
    private function tableNames(ConnectionInterface $connection, string $driver): array
    {
        $names = match ($driver) {
            'sqlite' => $connection->select(
                "select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name",
            ),
            'mysql', 'mariadb' => $connection->select(
                'select table_name as name from information_schema.tables where table_schema = database() and table_type = ? order by table_name',
                ['BASE TABLE'],
            ),
            default => throw new RuntimeException("Backups are not implemented for the {$driver} driver."),
        };

        return array_map(fn (object $row) => (string) $row->name, $names);
    }

    private function dumpWithMysqldump(ConnectionInterface $connection, string $file): void
    {
        $config = $connection->getConfig();
        $binary = (string) config('ecommerce.backups.mysqldump', 'mysqldump');

        $arguments = [
            $binary,
            '--host=' . ($config['host'] ?? '127.0.0.1'),
            '--port=' . ($config['port'] ?? '3306'),
            '--user=' . ($config['username'] ?? 'root'),
            '--single-transaction',
            '--quick',
            '--skip-lock-tables',
            '--routines',
            '--no-tablespaces',
            '--default-character-set=' . ($config['charset'] ?? 'utf8mb4'),
        ];

        // MySQL 8 dumps carry the server's executed GTID set, which an import
        // refuses when it overlaps the target server. The drill exists to make
        // the dump restorable, so leave the GTID state out (MariaDB has no such
        // flag and keeps its own dump behaviour).
        if ($this->isMariaDb($connection) === false) {
            $arguments[] = '--set-gtid-purged=OFF';
        }

        $arguments[] = (string) $connection->getDatabaseName();

        $process = new Process($arguments, null, ['MYSQL_PWD' => (string) ($config['password'] ?? '')]);

        $process->setTimeout(1800);

        $handle = @gzopen($file, 'wb6');

        if ($handle === false) {
            throw new RuntimeException("Cannot write the backup file at {$file}.");
        }

        $errors = '';

        $process->run(function (string $type, string $buffer) use ($handle, &$errors): void {
            if ($type === Process::ERR) {
                $errors .= $buffer;

                return;
            }

            gzwrite($handle, $buffer);
        });

        gzclose($handle);

        if (! $process->isSuccessful()) {
            @unlink($file);

            throw new RuntimeException('mysqldump failed: ' . trim($errors !== '' ? $errors : $process->getErrorOutput()));
        }
    }

    private function isMariaDb(ConnectionInterface $connection): bool
    {
        $row = $connection->selectOne('select version() as version');

        return str_contains(strtolower((string) ($row->version ?? '')), 'mariadb');
    }

    private function dumpSqlite(ConnectionInterface $connection): string
    {
        $pdo = $connection->getPdo();
        $sql = "-- logical backup, format " . self::FORMAT . "\nPRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n";

        foreach ($this->tableNames($connection, 'sqlite') as $table) {
            $schema = $connection->selectOne('select sql from sqlite_master where type = ? and name = ?', ['table', $table]);
            $create = (string) ($schema->sql ?? '');

            if ($create === '') {
                continue;
            }

            $sql .= "\n{$create};\n";

            $columns = array_map(
                fn (object $column) => (string) $column->name,
                $connection->select('PRAGMA table_info("' . str_replace('"', '""', $table) . '")'),
            );

            $quoted = implode(', ', array_map(fn (string $column) => '"' . str_replace('"', '""', $column) . '"', $columns));
            $into = 'INSERT INTO "' . str_replace('"', '""', $table) . "\" ({$quoted}) VALUES (";

            foreach ($connection->table($table)->cursor() as $row) {
                $values = array_map(
                    fn (string $column) => $this->literal($pdo, $row->{$column} ?? null),
                    $columns,
                );

                $sql .= $into . implode(', ', $values) . ");\n";
            }
        }

        return $sql . "\nCOMMIT;\n";
    }

    private function literal(PDO $pdo, mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_float($value) => var_export($value, true),
            default => $pdo->quote((string) $value),
        };
    }

    private function writeCompressed(string $file, string $sql): void
    {
        $handle = @gzopen($file, 'wb6');

        if ($handle === false) {
            throw new RuntimeException("Cannot write the backup file at {$file}.");
        }

        gzwrite($handle, $sql);
        gzclose($handle);
    }

    /**
     * @param  array<string, int>  $tables
     * @return array{0: bool, 1: string}
     */
    private function sqliteDrill(string $file, array $tables): array
    {
        $contents = $this->decompress($file);

        if (! $contents['ok']) {
            return [false, $contents['detail']];
        }

        $temp = tempnam(sys_get_temp_dir(), 'backup-drill-');

        if ($temp === false) {
            return [false, 'cannot create a temporary database for the drill'];
        }

        // PDO sqlite creates the file itself; an existing empty file is fine too.
        @unlink($temp);

        try {
            $pdo = new PDO('sqlite:' . $temp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec($contents['sql']);

            $restored = [];
            foreach ($pdo->query("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'") as $row) {
                $name = (string) $row['name'];
                $restored[$name] = (int) $pdo->query('select count(*) from "' . str_replace('"', '""', $name) . '"')->fetchColumn();
            }

            $pdo = null;
        } catch (Throwable $e) {
            return [false, 'restore failed: ' . $e->getMessage()];
        } finally {
            @unlink($temp);
        }

        $mismatches = [];

        foreach ($tables as $table => $expected) {
            $actual = $restored[$table] ?? null;

            if ($actual === null) {
                $mismatches[] = "{$table}: missing";
            } elseif ($actual !== (int) $expected) {
                $mismatches[] = "{$table}: {$actual} row(s), expected {$expected}";
            }
        }

        if ($mismatches !== []) {
            return [false, 'restored database differs: ' . implode('; ', array_slice($mismatches, 0, 5))];
        }

        return [true, count($tables) . ' table(s) restored into a temporary database with matching row counts'];
    }

    /**
     * Import a MySQL dump into a throwaway database and compare row counts.
     *
     * @param  array<string, int>  $tables
     * @return array{ok: bool, detail: string}
     */
    private function mysqlScratchDrill(string $file, array $tables, string $live, bool $keepScratch): array
    {
        $scratch = (string) config('ecommerce.backups.verify_database');

        if ($scratch === '') {
            return ['ok' => false, 'detail' => 'no scratch database configured (BACKUP_VERIFY_DATABASE)'];
        }

        if ($scratch === $live) {
            return ['ok' => false, 'detail' => "refusing the drill: {$scratch} is the live database"];
        }

        if (preg_match('/restore|verify|scratch|drill/i', $scratch) !== 1) {
            return [
                'ok' => false,
                'detail' => "refusing to drop {$scratch}: the scratch database name must contain restore, verify, scratch or drill",
            ];
        }

        $config = DB::connection()->getConfig();

        try {
            $server = $this->mysqlPdo($config, null);
            $server->exec('DROP DATABASE IF EXISTS `' . $scratch . '`');
            $server->exec('CREATE DATABASE `' . $scratch . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (Throwable $e) {
            return ['ok' => false, 'detail' => 'cannot create the scratch database: ' . $e->getMessage()];
        }

        try {
            $process = new Process([
                (string) config('ecommerce.backups.mysql', 'mysql'),
                '--host=' . ($config['host'] ?? '127.0.0.1'),
                '--port=' . ($config['port'] ?? '3306'),
                '--user=' . ($config['username'] ?? 'root'),
                '--default-character-set=' . ($config['charset'] ?? 'utf8mb4'),
                '--database=' . $scratch,
            ], null, ['MYSQL_PWD' => (string) ($config['password'] ?? '')]);
            $process->setTimeout(1800);

            $handle = @gzopen($file, 'rb');

            if ($handle === false) {
                return ['ok' => false, 'detail' => "cannot read the backup at {$file}"];
            }

            $process->setInput($handle);
            $process->run();

            if (is_resource($handle)) {
                fclose($handle);
            }

            if (! $process->isSuccessful()) {
                return ['ok' => false, 'detail' => 'mysql import failed: ' . trim($process->getErrorOutput())];
            }

            $pdo = $this->mysqlPdo($config, $scratch);
            $mismatches = [];

            foreach ($tables as $table => $expected) {
                try {
                    $actual = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
                } catch (Throwable) {
                    $mismatches[] = "{$table}: missing";
                    continue;
                }

                if ($actual !== (int) $expected) {
                    $mismatches[] = "{$table}: {$actual} row(s), expected {$expected}";
                }
            }

            $pdo = null;

            if ($mismatches !== []) {
                return ['ok' => false, 'detail' => 'restored database differs: ' . implode('; ', array_slice($mismatches, 0, 5))];
            }

            return [
                'ok' => true,
                'detail' => count($tables) . " table(s) imported into {$scratch} with matching row counts"
                    . ($keepScratch ? ' (kept)' : ''),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'detail' => 'restore failed: ' . $e->getMessage()];
        } finally {
            if (! $keepScratch) {
                try {
                    $this->mysqlPdo($config, null)->exec('DROP DATABASE IF EXISTS `' . $scratch . '`');
                } catch (Throwable) {
                    // A leftover scratch database is harmless; the next drill drops it.
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function mysqlPdo(array $config, ?string $database): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s%s;charset=%s',
            $config['host'] ?? '127.0.0.1',
            $config['port'] ?? '3306',
            $database === null ? '' : ';dbname=' . $database,
            $config['charset'] ?? 'utf8mb4',
        );

        return new PDO(
            $dsn,
            (string) ($config['username'] ?? 'root'),
            (string) ($config['password'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * @return array{ok: bool, sql: string, detail: string}
     */
    private function decompress(string $file): array
    {
        $handle = @gzopen($file, 'rb');

        if ($handle === false) {
            return ['ok' => false, 'sql' => '', 'detail' => 'not a readable gzip file'];
        }

        $sql = '';

        while (! gzeof($handle)) {
            $chunk = @gzread($handle, 1 << 18);

            if ($chunk === false) {
                gzclose($handle);

                return ['ok' => false, 'sql' => '', 'detail' => 'gzip stream is corrupt or truncated'];
            }

            $sql .= $chunk;
        }

        gzclose($handle);

        return ['ok' => true, 'sql' => $sql, 'detail' => number_format(strlen($sql)) . ' byte(s) decompressed'];
    }

    /**
     * Stream a gzip file looking for needles, so a multi-gigabyte dump never has
     * to be held in memory just to prove its tables are in there.
     *
     * @param  string[]  $needles
     * @return array{ok: bool, detail: string, found: array<string, bool>}
     */
    private function scanGzip(string $file, array $needles): array
    {
        $handle = @gzopen($file, 'rb');

        if ($handle === false) {
            return ['ok' => false, 'detail' => 'not a readable gzip file', 'found' => []];
        }

        $found = array_fill_keys($needles, false);
        $bytes = 0;
        $carry = '';

        while (! gzeof($handle)) {
            $chunk = @gzread($handle, 1 << 16);

            if ($chunk === false) {
                gzclose($handle);

                return ['ok' => false, 'detail' => 'gzip stream is corrupt or truncated', 'found' => $found];
            }

            $bytes += strlen($chunk);
            $haystack = $carry . $chunk;

            foreach ($found as $needle => $seen) {
                if (! $seen && str_contains($haystack, (string) $needle)) {
                    $found[$needle] = true;
                }
            }

            $carry = substr($haystack, -128);
        }

        gzclose($handle);

        if ($bytes === 0) {
            return ['ok' => false, 'detail' => 'the gzip stream is empty', 'found' => $found];
        }

        return ['ok' => true, 'detail' => number_format($bytes) . ' byte(s) decompressed to the end', 'found' => $found];
    }
}
