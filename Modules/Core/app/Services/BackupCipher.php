<?php

namespace Modules\Core\Services;

use RuntimeException;

/**
 * P7 — AES-256-GCM sealing for the off-site copy of a dump.
 *
 * The key comes from BACKUP_ENCRYPTION_KEY (base64, 32 bytes: `openssl rand
 * -base64 32`) and belongs in the deployment's secret store, never in the
 * object storage credentials. Whoever holds the bucket must not be able to
 * read a customer database, and a stolen dump must not be restorable.
 *
 * Sealed layout: `ZBK1` + 12-byte IV + 16-byte GCM tag + ciphertext. The magic
 * is authenticated as additional data, so the header cannot be edited, and the
 * tag makes a flipped byte fail to open rather than restore garbage.
 */
class BackupCipher
{
    public const MAGIC = 'ZBK1';

    public const CIPHER = 'aes-256-gcm';

    private const IV_BYTES = 12;

    private const TAG_BYTES = 16;

    private const KEY_BYTES = 32;

    /**
     * Whether a usable key is configured. Throws when the value is set but is
     * not 32 bytes of base64, because a half-configured key must not silently
     * ship plaintext.
     */
    public function configured(): bool
    {
        return $this->key() !== null;
    }

    public function seal(string $plaintext): string
    {
        return $this->sealWith($this->requireKey(), $plaintext);
    }

    /**
     * Seal with an explicit key, which is what key rotation needs: the old key
     * opens a copy and the new key seals it again.
     */
    public function sealWith(string $key, string $plaintext): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            self::MAGIC,
            self::TAG_BYTES,
        );

        if ($ciphertext === false) {
            throw new RuntimeException('Encrypting the backup failed: ' . (openssl_error_string() ?: 'unknown error'));
        }

        return self::MAGIC . $iv . $tag . $ciphertext;
    }

    public function open(string $sealed): string
    {
        return $this->openWith($this->requireKey(), $sealed);
    }

    public function openWith(string $key, string $sealed): string
    {
        $header = strlen(self::MAGIC) + self::IV_BYTES + self::TAG_BYTES;

        if (strlen($sealed) <= $header || ! str_starts_with($sealed, self::MAGIC)) {
            throw new RuntimeException('not a sealed backup: the object has no ' . self::MAGIC . ' header');
        }

        $iv = substr($sealed, strlen(self::MAGIC), self::IV_BYTES);
        $tag = substr($sealed, strlen(self::MAGIC) + self::IV_BYTES, self::TAG_BYTES);
        $plaintext = openssl_decrypt(
            substr($sealed, $header),
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            self::MAGIC,
        );

        if ($plaintext === false) {
            throw new RuntimeException('cannot decrypt: the key is wrong or the object was modified');
        }

        return $plaintext;
    }

    /**
     * The configured key as raw bytes, or null when none is set.
     */
    public function configuredKey(): ?string
    {
        return $this->key();
    }

    /**
     * Turn a base64 key from the environment into raw bytes, refusing anything
     * that is not exactly 32 bytes.
     */
    public function keyFrom(string $encoded, string $name = 'BACKUP_ENCRYPTION_KEY'): string
    {
        $key = base64_decode(trim($encoded), true);

        if ($key === false || strlen($key) !== self::KEY_BYTES) {
            throw new RuntimeException(
                "{$name} must be " . self::KEY_BYTES . ' bytes of base64 (openssl rand -base64 32).',
            );
        }

        return $key;
    }

    private function requireKey(): string
    {
        return $this->key() ?? throw new RuntimeException(
            'Cannot encrypt or decrypt a backup without BACKUP_ENCRYPTION_KEY (openssl rand -base64 32).',
        );
    }

    private function key(): ?string
    {
        $encoded = trim((string) config('ecommerce.backups.offsite.key', ''));

        return $encoded === '' ? null : $this->keyFrom($encoded);
    }
}
