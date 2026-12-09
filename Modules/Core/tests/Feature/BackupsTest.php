<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Services\BackupCipher;
use Modules\Core\Services\BackupService;
use RuntimeException;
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

/**
 * Point backups at a fake object storage disk, which is what proves the upload
 * path without any network or credentials.
 */
function backupsOffsite(): void
{
    Storage::fake('offsite');

    config([
        'ecommerce.backups.offsite.disk' => 'offsite',
        'ecommerce.backups.offsite.prefix' => 'backups',
        'ecommerce.backups.offsite.key' => backupsKey(),
    ]);
}

function backupsKey(string $byte = 'k'): string
{
    return base64_encode(str_repeat($byte, 32));
}

beforeEach(function () {
    config([
        'ecommerce.backups.enabled' => true,
        'ecommerce.backups.path' => storage_path('framework/testing/backups-' . uniqid()),
        'ecommerce.backups.keep' => 3,
        'ecommerce.backups.offsite.disk' => null,
        'ecommerce.backups.offsite.prefix' => 'backups',
        'ecommerce.backups.offsite.key' => backupsKey(),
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

/*
|--------------------------------------------------------------------------
| Off-site object storage
|--------------------------------------------------------------------------
|
| The copy that survives this machine: sealed with AES-256-GCM, uploaded with
| its manifest, downloaded and drilled again.
*/

it('ships a sealed copy and its manifest to object storage', function () {
    backupsOffsite();

    $manifest = app(BackupService::class)->create();
    $offsite = $manifest['offsite'];
    $sealed = Storage::disk('offsite')->get($offsite['object']);

    Storage::disk('offsite')->assertExists($offsite['object']);
    Storage::disk('offsite')->assertExists($offsite['manifest_object']);

    expect(str_starts_with($sealed, BackupCipher::MAGIC_V2))->toBeTrue()
        // A sealed object must never contain the dump in a readable form.
        ->and($sealed)->not->toContain('INSERT INTO')
        ->and($offsite['disk'])->toBe('offsite')
        ->and($offsite['encryption']['cipher'])->toBe('aes-256-gcm')
        ->and($offsite['encryption']['format'])->toBe(BackupCipher::FORMAT_CHUNKED)
        ->and($offsite['encryption']['sealed_bytes'])->toBe(strlen($sealed))
        ->and($offsite['encryption']['sealed_sha256'])->toBe(hash('sha256', $sealed))
        ->and(hash('sha256', app(BackupCipher::class)->open($sealed)))->toBe($manifest['sha256']);

    $remote = json_decode((string) Storage::disk('offsite')->get($offsite['manifest_object']), true);

    // The shipped manifest is the local one plus where the sealed copy went, so
    // a machine that lost its local disk can still describe its own backups.
    expect($remote['sha256'])->toBe($manifest['sha256'])
        ->and($remote['tables'])->toHaveKey('orders')
        ->and($remote['offsite']['object'])->toBe($offsite['object'])
        ->and(app(BackupService::class)->readManifest($manifest['manifest'])['offsite']['object'])->toBe($offsite['object']);
});

it('ships a dump sealed in many chunks and restores it', function () {
    backupsOffsite();
    // A small chunk turns the test dump into a genuinely multi-chunk object.
    config(['ecommerce.backups.offsite.chunk_bytes' => 1024]);

    $manifest = app(BackupService::class)->create();
    $encryption = $manifest['offsite']['encryption'];

    expect($encryption['format'])->toBe(BackupCipher::FORMAT_CHUNKED)
        ->and($encryption['chunk_bytes'])->toBe(1024)
        ->and($encryption['sealed_bytes'])->toBeGreaterThan(1024);

    $result = app(BackupService::class)->verifyOffsite();
    $checks = array_column($result['checks'], 'ok', 'check');
    $decrypt = collect($result['checks'])->firstWhere('check', 'decrypt');

    expect($result['ok'])->toBeTrue()
        ->and($checks['transport'])->toBeTrue()
        ->and($checks['decrypt'])->toBeTrue()
        ->and($checks['restore'])->toBeTrue()
        ->and($decrypt['detail'])->toContain('chunk(s)');
});

it('downloads the off-site copy and drills it like a local backup', function () {
    backupsOffsite();
    app(BackupService::class)->create();

    $result = app(BackupService::class)->verifyOffsite();
    $checks = array_column($result['checks'], 'ok', 'check');

    expect($result['ok'])->toBeTrue()
        ->and($result['drill'])->toBe('sqlite-restore')
        ->and($checks)->toHaveKeys([
            'manifest', 'offsite', 'transport', 'decrypt', 'format', 'file', 'size', 'checksum', 'restore', 'tables',
        ])
        ->and($checks['transport'])->toBeTrue()
        ->and($checks['decrypt'])->toBeTrue()
        ->and($checks['checksum'])->toBeTrue()
        ->and($checks['restore'])->toBeTrue();
});

it('fails the off-site drill when the stored object was replaced', function () {
    backupsOffsite();

    $manifest = app(BackupService::class)->create();
    Storage::disk('offsite')->put($manifest['offsite']['object'], BackupCipher::MAGIC . str_repeat('x', 64));

    $result = app(BackupService::class)->verifyOffsite();
    $checks = array_column($result['checks'], 'ok', 'check');

    expect($result['ok'])->toBeFalse()
        ->and($checks['transport'])->toBeFalse();
});

it('cannot open a copy sealed with a different key', function () {
    backupsOffsite();
    app(BackupService::class)->create();

    config(['ecommerce.backups.offsite.key' => backupsKey('z')]);

    $result = app(BackupService::class)->verifyOffsite();
    $checks = array_column($result['checks'], 'ok', 'check');

    expect($result['ok'])->toBeFalse()
        ->and($checks['transport'])->toBeTrue()
        ->and($checks['decrypt'])->toBeFalse()
        ->and(collect($result['checks'])->firstWhere('check', 'decrypt')['detail'])->toContain('the key is wrong or the object was modified');
});

it('fails loudly when the upload itself fails', function () {
    backupsOffsite();

    // A disk with throw=false reports a failed upload by returning false. That
    // must fail the backup instead of logging it as shipped.
    $disk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturn(false);

    app('filesystem')->set('offsite', $disk);

    expect(fn () => app(BackupService::class)->create())
        ->toThrow(RuntimeException::class, 'Uploading');
});

it('refuses to ship a backup without an encryption key', function () {
    backupsOffsite();
    config(['ecommerce.backups.offsite.key' => null]);

    expect(fn () => app(BackupService::class)->create())
        ->toThrow(RuntimeException::class, 'BACKUP_ENCRYPTION_KEY');

    // Nothing readable may reach the bucket on a misconfiguration.
    expect(Storage::disk('offsite')->allFiles())->toBe([]);
});

it('keeps working locally when no off-site disk is configured', function () {
    Storage::fake('offsite');

    $manifest = app(BackupService::class)->create();

    expect($manifest)->not->toHaveKey('offsite')
        ->and(Storage::disk('offsite')->allFiles())->toBe([]);

    $result = app(BackupService::class)->verifyOffsite();

    expect($result['ok'])->toBeFalse()
        ->and($result['drill'])->toBe('none')
        ->and($result['checks'][0]['detail'])->toContain('BACKUP_OFFSITE_DISK');
});

it('fetches and decrypts the off-site backup for a restore', function () {
    backupsOffsite();

    $manifest = app(BackupService::class)->create();
    $to = storage_path('framework/testing/restore-' . uniqid() . '.sql.gz');

    $this->artisan('backups:fetch', ['--to' => $to])
        ->expectsOutputToContain('Fetched')
        ->expectsOutputToContain('gunzip -c')
        ->assertExitCode(0);

    $handle = gzopen($to, 'rb');
    $sql = '';

    while ($handle !== false && ! gzeof($handle)) {
        $sql .= (string) gzread($handle, 1 << 16);
    }

    if ($handle !== false) {
        gzclose($handle);
    }

    expect(is_file($to))->toBeTrue()
        ->and(hash_file('sha256', $to))->toBe($manifest['sha256'])
        ->and($sql)->toContain('INSERT INTO');

    @unlink($to);
});

it('verifies the off-site copy from the command', function () {
    backupsOffsite();
    app(BackupService::class)->create();

    $exit = Artisan::call('backups:verify', ['--offsite' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain('[ok] decrypt')
        ->and($output)->toContain('Backup verified with a sqlite-restore drill.');
});

it('lists what has been shipped so a restore can pick one', function () {
    backupsOffsite();

    $first = app(BackupService::class)->create();
    $second = app(BackupService::class)->create();

    $exit = Artisan::call('backups:fetch', ['--list' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain(basename($first['offsite']['manifest_object']))
        ->and($output)->toContain(basename($second['offsite']['manifest_object']))
        ->and($output)->toContain('table(s)');
});

it('fails the off-site command when nothing has been shipped', function () {
    backupsOffsite();

    $this->artisan('backups:verify', ['--offsite' => true])
        ->expectsOutputToContain('no backup manifest has been shipped')
        ->assertExitCode(1);

    $this->artisan('backups:fetch')
        ->expectsOutputToContain('Nothing was fetched')
        ->assertExitCode(1);
});

it('re-seals the retained off-site copies under a new key', function () {
    backupsOffsite();

    $backups = app(BackupService::class);
    $first = $backups->create();
    $second = $backups->create();

    // Rotate: the new key is in place, the old one is only used to open.
    config([
        'ecommerce.backups.offsite.key' => backupsKey('n'),
        'ecommerce.backups.offsite.previous_key' => backupsKey('k'),
    ]);

    // Before the rotation the new key cannot open the copies.
    expect($backups->verifyOffsite($first['offsite']['manifest_object'])['ok'])->toBeFalse();

    $this->artisan('backups:rotate-key')
        ->expectsOutputToContain('2 re-sealed, 0 already current, 0 failed.')
        ->assertExitCode(0);

    foreach ([$first, $second] as $manifest) {
        $object = $manifest['offsite']['object'];
        $sealed = (string) Storage::disk('offsite')->get($object);
        $remote = json_decode((string) Storage::disk('offsite')->get($manifest['offsite']['manifest_object']), true);

        // The copy in the bucket opens with the new key and still holds the
        // same dump, and its manifest describes the bytes that are there now.
        expect(hash('sha256', app(BackupCipher::class)->open($sealed)))->toBe($manifest['sha256'])
            ->and($remote['offsite']['encryption']['sealed_sha256'])->toBe(hash('sha256', $sealed))
            ->and($remote['offsite']['encryption']['sealed_bytes'])->toBe(strlen($sealed))
            ->and($remote['offsite']['encryption']['rotated_at'])->not->toBeNull();
    }

    // The full drill passes with only the new key configured.
    $result = $backups->verifyOffsite($second['offsite']['manifest_object']);

    expect($result['ok'])->toBeTrue()
        ->and($result['drill'])->toBe('sqlite-restore');
});

it('does not touch the bucket on a dry run', function () {
    backupsOffsite();

    $manifest = app(BackupService::class)->create();
    $object = $manifest['offsite']['object'];
    $before = (string) Storage::disk('offsite')->get($object);
    $manifestBefore = (string) Storage::disk('offsite')->get($manifest['offsite']['manifest_object']);

    config(['ecommerce.backups.offsite.key' => backupsKey('n')]);

    $result = app(BackupService::class)->rotateKey(backupsKey('k'), dryRun: true);

    expect($result['rotated'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($result['objects'][0]['status'])->toBe('would-rotate')
        ->and((string) Storage::disk('offsite')->get($object))->toBe($before)
        ->and((string) Storage::disk('offsite')->get($manifest['offsite']['manifest_object']))->toBe($manifestBefore);
});

it('finishes an interrupted rotation when it runs again', function () {
    backupsOffsite();

    $backups = app(BackupService::class);
    $backups->create();

    config(['ecommerce.backups.offsite.key' => backupsKey('n')]);

    $first = $backups->rotateKey(backupsKey('k'));
    $second = $backups->rotateKey(backupsKey('k'));

    expect($first['rotated'])->toBe(1)
        ->and($second['rotated'])->toBe(0)
        ->and($second['already'])->toBe(1)
        ->and($second['failed'])->toBe(0)
        ->and($backups->verifyOffsite()['ok'])->toBeTrue();
});

it('refuses to rotate with the wrong previous key and leaves the copies alone', function () {
    backupsOffsite();

    $manifest = app(BackupService::class)->create();
    $object = $manifest['offsite']['object'];
    $before = (string) Storage::disk('offsite')->get($object);

    config(['ecommerce.backups.offsite.key' => backupsKey('n')]);

    $result = app(BackupService::class)->rotateKey(backupsKey('z'));

    expect($result['failed'])->toBe(1)
        ->and($result['rotated'])->toBe(0)
        ->and($result['objects'][0]['detail'])->toContain('the previous key does not open it')
        ->and((string) Storage::disk('offsite')->get($object))->toBe($before);
});

it('asks for the previous key instead of guessing', function () {
    backupsOffsite();
    app(BackupService::class)->create();

    config([
        'ecommerce.backups.offsite.key' => backupsKey('n'),
        'ecommerce.backups.offsite.previous_key' => null,
    ]);

    $this->artisan('backups:rotate-key')
        ->expectsOutputToContain('BACKUP_ENCRYPTION_KEY_PREVIOUS')
        ->assertExitCode(1);
});

it('prunes the off-site copies along with the local backups', function () {
    backupsOffsite();

    $backups = app(BackupService::class);
    $first = $backups->create();
    $backups->create();

    // Make the ordering explicit instead of relying on two timestamps landing
    // in the same second.
    $aged = $backups->readManifest($first['manifest']);
    $aged['created_at'] = now()->subDay()->toIso8601String();
    unset($aged['manifest']);
    file_put_contents($first['manifest'], json_encode($aged));

    Storage::disk('offsite')->assertExists($first['offsite']['object']);

    $pruned = $backups->prune(1);

    expect(count($pruned['offsite_deleted']))->toBe(2);

    Storage::disk('offsite')->assertMissing($first['offsite']['object']);
    Storage::disk('offsite')->assertMissing($first['offsite']['manifest_object']);
});
