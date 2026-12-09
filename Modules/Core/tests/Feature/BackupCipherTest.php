<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Support\Facades\File;
use Modules\Core\Services\BackupCipher;
use RuntimeException;
use Tests\TestCase;

uses(TestCase::class);

/**
 * P7 — the sealed off-site copy is written and read one chunk at a time, so a
 * large database never has to fit in memory.
 */
function cipherKey(string $byte = 'k'): string
{
    return base64_encode(str_repeat($byte, 32));
}

beforeEach(function () {
    $this->dir = storage_path('framework/testing/cipher-' . uniqid());
    File::ensureDirectoryExists($this->dir);

    config([
        'ecommerce.backups.offsite.key' => cipherKey(),
        // 1 KiB is the smallest chunk the cipher allows, so these are real
        // boundaries rather than a test-only setting.
        'ecommerce.backups.offsite.chunk_bytes' => 1024,
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

it('round-trips payloads that land on and around a chunk boundary', function () {
    $cipher = app(BackupCipher::class);

    foreach ([0, 1, 1023, 1024, 1025, 2048, 2049, 4096] as $size) {
        $plain = $size === 0 ? '' : random_bytes($size);
        $source = "{$this->dir}/plain-{$size}";
        $sealed = "{$this->dir}/sealed-{$size}";
        $restored = "{$this->dir}/restored-{$size}";

        file_put_contents($source, $plain);

        $result = $cipher->sealStream($source, $sealed);
        $opened = $cipher->openStream($sealed, $restored);

        expect(file_get_contents($restored))->toBe($plain)
            ->and($result['chunks'])->toBe((int) ceil($size / 1024))
            ->and($result['plaintext_bytes'])->toBe($size)
            ->and($opened['plaintext_bytes'])->toBe($size)
            ->and($opened['format'])->toBe(BackupCipher::FORMAT_CHUNKED);
    }
});

it('seals and opens a 24 MiB dump without holding it in memory', function () {
    // One MiB chunks, the production default.
    config(['ecommerce.backups.offsite.chunk_bytes' => 1048576]);

    $size = 24 * 1024 * 1024;
    $source = "{$this->dir}/big.sql.gz";
    $handle = fopen($source, 'wb');
    $block = random_bytes(256 * 1024);

    for ($i = 0; $i < 96; $i++) {
        fwrite($handle, $block);
    }

    fclose($handle);

    $cipher = app(BackupCipher::class);
    $before = memory_get_peak_usage(true);
    $result = $cipher->sealStream($source, $sealed = "{$this->dir}/big.enc");
    $sealPeak = memory_get_peak_usage(true) - $before;

    expect($result['chunks'])->toBe(24)
        ->and($result['plaintext_bytes'])->toBe($size)
        // The proof: encrypting 24 MiB must not need anything near 24 MiB.
        ->and($sealPeak)->toBeLessThan(8 * 1024 * 1024);

    $before = memory_get_peak_usage(true);
    $opened = $cipher->openStream($sealed, $out = "{$this->dir}/big.out");
    $openPeak = memory_get_peak_usage(true) - $before;

    expect(hash_file('sha256', $out))->toBe(hash_file('sha256', $source))
        ->and($opened['plaintext_bytes'])->toBe($size)
        ->and($opened['chunks'])->toBe(24)
        ->and($openPeak)->toBeLessThan(8 * 1024 * 1024);
});

it('refuses a truncated stream instead of restoring a short dump', function () {
    $cipher = app(BackupCipher::class);
    file_put_contents($source = "{$this->dir}/t.sql.gz", random_bytes(500));
    $cipher->sealStream($source, $sealed = "{$this->dir}/t.enc");

    // Cut the 20-byte end marker: the stream now stops without saying so.
    $bytes = (string) file_get_contents($sealed);
    file_put_contents($sealed, substr($bytes, 0, -20));

    expect(fn () => $cipher->openStream($sealed, "{$this->dir}/t.out"))
        ->toThrow(RuntimeException::class, 'truncated');
});

it('refuses a stream whose chunk was changed in the bucket', function () {
    $cipher = app(BackupCipher::class);
    file_put_contents($source = "{$this->dir}/x.sql.gz", random_bytes(500));
    $cipher->sealStream($source, $sealed = "{$this->dir}/x.enc");

    $bytes = (string) file_get_contents($sealed);
    // Header (4 + 8), then a record header (4) and tag (16), then ciphertext.
    $offset = strlen(BackupCipher::MAGIC_V2) + 8 + 4 + 16 + 10;
    $bytes[$offset] = chr(ord($bytes[$offset]) ^ 0xFF);
    file_put_contents($sealed, $bytes);

    expect(fn () => $cipher->openStream($sealed, "{$this->dir}/x.out"))
        ->toThrow(RuntimeException::class, 'the key is wrong or the object was modified');
});

it('still opens a copy sealed with the old single-message format', function () {
    $key = (string) base64_decode(cipherKey(), true);
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt('legacy dump contents', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, BackupCipher::MAGIC, 16);

    file_put_contents($legacy = "{$this->dir}/legacy.enc", BackupCipher::MAGIC . $iv . $tag . $ciphertext);

    $result = app(BackupCipher::class)->openStream($legacy, $out = "{$this->dir}/legacy.out");

    expect(file_get_contents($out))->toBe('legacy dump contents')
        ->and($result['format'])->toBe(BackupCipher::FORMAT_SINGLE)
        ->and($result['plaintext_bytes'])->toBe(20);
});
