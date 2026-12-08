<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Modules\Core\Services\BackupService;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * P7 — `backups:create` writes a dump with a manifest; `backups:verify` proves
 * it can be restored rather than trusting that it exists.
 */
function backupsDir(): string
{
    return (string) config('ecommerce.backups.path');
}

beforeEach(function () {
    config([
        'ecommerce.backups.enabled' => true,
        'ecommerce.backups.path' => storage_path('framework/testing/backups-' . uniqid()),
        'ecommerce.backups.keep' => 3,
    ]);
});

afterEach(function () {
    File::deleteDirectory(backupsDir());
});

it('writes a backup and a manifest that describes what it holds', function () {
    $manifest = app(BackupService::class)->create();

    $file = dirname($manifest['manifest']) . '/' . $manifest['file'];

    expect(is_file($manifest['manifest']))->toBeTrue()
        ->and(is_file($file))->toBeTrue()
        ->and($manifest['driver'])->toBe('sqlite')
        ->and($manifest['bytes'])->toBeGreaterThan(0)
        ->and($manifest['tables'])->toHaveKey('users')
        ->and($manifest['tables'])->toHaveKey('orders')
        ->and(hash_file('sha256', $file))->toBe($manifest['sha256'])
        ->and(app(BackupService::class)->readManifest($manifest['manifest'])['sha256'])->toBe($manifest['sha256']);
});

it('verifies a fresh backup with a real restore drill', function () {
    $manifest = app(BackupService::class)->create();

    $result = app(BackupService::class)->verify($manifest['manifest']);
    $checks = array_column($result['checks'], 'ok', 'check');

    expect($result['ok'])->toBeTrue()
        ->and($result['drill'])->toBe('sqlite-restore')
        ->and($checks)->toHaveKeys(['manifest', 'format', 'file', 'size', 'checksum', 'restore', 'tables'])
        ->and($checks['checksum'])->toBeTrue()
        ->and($checks['restore'])->toBeTrue();
});

it('rejects a backup whose bytes changed after it was written', function () {
    $manifest = app(BackupService::class)->create();
    $file = dirname($manifest['manifest']) . '/' . $manifest['file'];

    $bytes = (string) file_get_contents($file);
    $bytes[strlen($bytes) - 6] = chr(ord($bytes[strlen($bytes) - 6]) ^ 0xFF);
    file_put_contents($file, $bytes);

    $result = app(BackupService::class)->verify($manifest['manifest']);
    $checks = array_column($result['checks'], 'ok', 'check');

    expect($result['ok'])->toBeFalse()
        ->and($checks['checksum'])->toBeFalse();
});

it('catches corruption that a matching checksum cannot hide', function () {
    $manifest = app(BackupService::class)->create();
    $file = dirname($manifest['manifest']) . '/' . $manifest['file'];

    // Truncate the dump and update the manifest, so the checksum is honest and
    // only the drill itself can notice that the backup is useless.
    $bytes = (string) file_get_contents($file);
    file_put_contents($file, substr($bytes, 0, intdiv(strlen($bytes), 2)));

    $manifest['bytes'] = filesize($file);
    $manifest['sha256'] = hash_file('sha256', $file);
    unset($manifest['manifest']);
    file_put_contents(dirname($file) . '/' . basename($file, '.sql.gz') . '.json', json_encode($manifest));

    $result = app(BackupService::class)->verify(dirname($file) . '/' . basename($file, '.sql.gz') . '.json');
    $checks = array_column($result['checks'], 'ok', 'check');

    expect($result['ok'])->toBeFalse()
        ->and($checks['checksum'])->toBeTrue()
        ->and($checks['restore'])->toBeFalse();
});

it('reports a row count mismatch between the manifest and the restored dump', function () {
    $manifest = app(BackupService::class)->create();
    $manifestPath = $manifest['manifest'];

    $manifest['tables']['users'] = (int) $manifest['tables']['users'] + 1;
    unset($manifest['manifest']);
    file_put_contents($manifestPath, json_encode($manifest));

    $result = app(BackupService::class)->verify($manifestPath);

    expect($result['ok'])->toBeFalse()
        ->and(collect($result['checks'])->firstWhere('check', 'restore')['detail'])->toContain('users:');
});

it('keeps only the configured number of backups', function () {
    $backups = app(BackupService::class);

    $backups->create();
    $backups->create();
    $backups->create();

    $pruned = $backups->prune(2);

    expect($pruned['kept'])->toBe(2)
        ->and(count($pruned['deleted']))->toBe(1)
        ->and(count(glob(backupsDir() . '/backup-*.json') ?: []))->toBe(2)
        ->and(count(glob(backupsDir() . '/backup-*.sql.gz') ?: []))->toBe(2);
});

it('creates and prunes backups from the command', function () {
    $this->artisan('backups:create')->assertExitCode(0);
    $this->artisan('backups:create')->assertExitCode(0);

    $this->artisan('backups:create', ['--keep' => 1])
        ->expectsOutputToContain('Backup written:')
        ->expectsOutputToContain('Retention: 1 backup(s) kept, 2 removed.')
        ->assertExitCode(0);

    expect(count(glob(backupsDir() . '/backup-*.json') ?: []))->toBe(1);
});

it('verifies the newest backup from the command', function () {
    app(BackupService::class)->create();

    $exit = Artisan::call('backups:verify');
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain('[ok] checksum')
        ->and($output)->toContain('Backup verified with a sqlite-restore drill.');
});

it('fails verification when nothing has been backed up', function () {
    $this->artisan('backups:verify')
        ->expectsOutputToContain('no backup has been written yet')
        ->assertExitCode(1);
});

it('does nothing when backups are switched off', function () {
    config(['ecommerce.backups.enabled' => false]);

    $this->artisan('backups:create')
        ->expectsOutputToContain('Backups are disabled')
        ->assertExitCode(0);

    expect(glob(backupsDir() . '/backup-*.json') ?: [])->toBe([]);
});
