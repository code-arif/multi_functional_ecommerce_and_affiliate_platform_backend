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
        $key = $this->key() ?? throw new RuntimeException(
            'Cannot encrypt a backup without BACKUP_ENCRYPTION_KEY (openssl rand -base64 32).',
        );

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
        $key = $this->key() ?? throw new RuntimeException(
            'Cannot decrypt a backup without BACKUP_ENCRYPTION_KEY (openssl rand -base64 32).',
        );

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

    private function key(): ?string
    {
        $encoded = trim((string) config('ecommerce.backups.offsite.key', ''));

        if ($encoded === '') {
            return null;
        }

        $key = base64_decode($encoded, true);

        if ($key === false || strlen($key) !== self::KEY_BYTES) {
            throw new RuntimeException(
                'BACKUP_ENCRYPTION_KEY must be ' . self::KEY_BYTES . ' bytes of base64 (openssl rand -base64 32).',
            );
        }

        return $key;
    }
}
