<?php

namespace Modules\Core\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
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
 */
class BackupService
{
    public const FORMAT = 1;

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
     * @return array<string, mixed> the manifest, with `manifest` holding its path
     */
    public function create(): array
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

        return $manifest;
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

        $checks = [];
        $add = function (string $check, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['check' => $check, 'ok' => $ok, 'detail' => $detail];
        };

        $manifest = $this->readManifest($manifestPath);
        $drill = 'none';

        if ($manifest === null) {
            $add('manifest', false, "cannot read a backup manifest at {$manifestPath}");

            return ['ok' => false, 'manifest' => $manifestPath, 'drill' => $drill, 'checks' => $checks];
        }

        $add('manifest', true, sprintf(
            '%s backup of %s, written %s',
            $manifest['driver'] ?? 'unknown',
            $manifest['database'] ?? 'unknown',
            $manifest['created_at'] ?? 'unknown',
        ));
        $add('format', ($manifest['format'] ?? null) === self::FORMAT, 'format ' . ($manifest['format'] ?? 'missing') . ' (this build reads ' . self::FORMAT . ')');

        $file = dirname($manifestPath) . '/' . (string) ($manifest['file'] ?? '');
        $exists = is_file($file);
        $add('file', $exists, $exists ? $file : "missing: {$file}");

        if (! $exists) {
            return ['ok' => false, 'manifest' => $manifestPath, 'drill' => $drill, 'checks' => $checks];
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
            'manifest' => $manifestPath,
            'drill' => $drill,
            'checks' => $checks,
        ];
    }

    /**
     * @return array{kept: int, deleted: string[]}
     */
    public function prune(?int $keep = null): array
    {
        $keep = max(1, $keep ?? (int) config('ecommerce.backups.keep', 14));
        $manifests = $this->manifests();
        $deleted = [];

        foreach (array_slice($manifests, $keep) as $manifestPath) {
            $manifest = $this->readManifest($manifestPath);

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

        return ['kept' => min(count($manifests), $keep), 'deleted' => $deleted];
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
