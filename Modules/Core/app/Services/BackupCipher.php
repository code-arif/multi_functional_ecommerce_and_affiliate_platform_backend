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
 * A dump is sealed in chunks so a multi-gigabyte database never has to sit in
 * memory (`sealStream` / `openStream`). Layout:
 *
 *     ZBK2 | 8-byte nonce prefix | records...
 *     record = 4-byte ciphertext length | 16-byte tag | ciphertext
 *     end    = 0xFFFFFFFF             | 16-byte tag | (no ciphertext)
 *
 * Each chunk uses a 12-byte nonce made of the prefix plus its index, and
 * authenticates `ZBK2`, its index and a data/end marker as additional data. So
 * a reordered chunk, a truncated stream (no end marker) and a flipped byte all
 * fail to open instead of restoring a quietly damaged database.
 *
 * `ZBK1` is the original single-message format. It is still readable so copies
 * written before chunking can be fetched; the next rotation re-seals them in the
 * chunked format.
 */
class BackupCipher
{
    public const MAGIC = 'ZBK1';

    public const MAGIC_V2 = 'ZBK2';

    public const CIPHER = 'aes-256-gcm';

    public const FORMAT_SINGLE = 1;

    public const FORMAT_CHUNKED = 2;

    public const DEFAULT_CHUNK_BYTES = 1048576;

    /** Marks the end of a chunked stream, so a truncated object is detectable. */
    private const FINAL_LENGTH = 0xFFFFFFFF;

    private const IV_BYTES = 12;

    private const NONCE_PREFIX_BYTES = 8;

    private const TAG_BYTES = 16;

    private const LENGTH_BYTES = 4;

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

    /**
     * How much plaintext one chunk holds. Read per call so a test can shrink it
     * and a deployment can raise it without code changes.
     */
    public function chunkBytes(): int
    {
        return max(1024, (int) config('ecommerce.backups.offsite.chunk_bytes', self::DEFAULT_CHUNK_BYTES));
    }

    /**
     * Seal a file (or stream) into another without reading the whole dump.
     *
     * @param  resource|string  $source
     * @param  resource|string  $destination
     * @return array{bytes: int, sha256: string, chunks: int, format: int}
     */
    public function sealStream(mixed $source, mixed $destination): array
    {
        return $this->sealStreamWith($this->requireKey(), $source, $destination);
    }

    /**
     * @param  resource|string  $source
     * @param  resource|string  $destination
     * @return array{bytes: int, sha256: string, chunks: int, format: int}
     */
    public function sealStreamWith(string $key, mixed $source, mixed $destination): array
    {
        [$in, $closeIn] = $this->openRead($source, 'the dump');
        [$out, $closeOut] = $this->openWrite($destination, 'the sealed backup');

        try {
            $hash = hash_init('sha256');
            $bytes = 0;
            $chunks = 0;
            $plaintextBytes = 0;

            $write = function (string $data) use ($out, $hash, &$bytes): void {
                if (fwrite($out, $data) === false) {
                    throw new RuntimeException('Cannot write the sealed backup.');
                }

                hash_update($hash, $data);
                $bytes += strlen($data);
            };

            $prefix = random_bytes(self::NONCE_PREFIX_BYTES);
            $write(self::MAGIC_V2 . $prefix);

            $size = $this->chunkBytes();

            while (($chunk = $this->readChunk($in, $size, 'the dump')) !== '') {
                $tag = '';
                $ciphertext = openssl_encrypt(
                    $chunk,
                    self::CIPHER,
                    $key,
                    OPENSSL_RAW_DATA,
                    $this->nonce($prefix, $chunks),
                    $tag,
                    $this->additionalData($chunks, false),
                    self::TAG_BYTES,
                );

                if ($ciphertext === false) {
                    throw new RuntimeException('Encrypting the backup failed: ' . (openssl_error_string() ?: 'unknown error'));
                }

                $write(pack('N', strlen($ciphertext)) . $tag . $ciphertext);
                $plaintextBytes += strlen($chunk);
                $chunks++;
            }

            // The end record proves the stream reached its end: a truncated
            // object has no such record, so it cannot be mistaken for a short
            // but valid dump.
            $tag = '';
            $end = openssl_encrypt(
                '',
                self::CIPHER,
                $key,
                OPENSSL_RAW_DATA,
                $this->nonce($prefix, $chunks),
                $tag,
                $this->additionalData($chunks, true),
                self::TAG_BYTES,
            );

            if ($end === false) {
                throw new RuntimeException('Sealing the end of the backup stream failed.');
            }

            $write(pack('N', self::FINAL_LENGTH) . $tag . $end);

            return [
                'bytes' => $bytes,
                'plaintext_bytes' => $plaintextBytes,
                'sha256' => hash_final($hash),
                'chunks' => $chunks,
                'format' => self::FORMAT_CHUNKED,
            ];
        } finally {
            if ($closeOut) {
                fclose($out);
            }

            if ($closeIn) {
                fclose($in);
            }
        }
    }

    /**
     * Open a sealed file (or stream) into another, one chunk at a time.
     *
     * @param  resource|string  $source
     * @param  resource|string  $destination
     * @return array{bytes: int, sha256: string, chunks: int, format: int}
     */
    public function openStream(mixed $source, mixed $destination): array
    {
        return $this->openStreamWith($this->requireKey(), $source, $destination);
    }

    /**
     * @param  resource|string  $source
     * @param  resource|string  $destination
     * @return array{bytes: int, sha256: string, chunks: int, format: int}
     */
    public function openStreamWith(string $key, mixed $source, mixed $destination): array
    {
        [$in, $closeIn] = $this->openRead($source, 'the sealed backup');
        [$out, $closeOut] = $this->openWrite($destination, 'the restored dump');

        try {
            $hash = hash_init('sha256');
            $bytes = 0;

            $read = function (int $length) use ($in, $hash, &$bytes): string {
                $data = $this->readChunk($in, $length, 'the sealed backup');
                hash_update($hash, $data);
                $bytes += strlen($data);

                return $data;
            };

            $magic = $read(strlen(self::MAGIC));

            if ($magic === self::MAGIC) {
                // Legacy single-message copy: it has to be read in one piece,
                // which is exactly why the chunked format exists.
                $rest = stream_get_contents($in);

                if ($rest === false) {
                    throw new RuntimeException('Cannot read the sealed backup.');
                }

                hash_update($hash, $rest);
                $bytes += strlen($rest);

                $plaintext = $this->openSingleMessage($key, $rest);

                if (fwrite($out, $plaintext) === false) {
                    throw new RuntimeException('Cannot write the restored dump.');
                }

                return [
                    'bytes' => $bytes,
                    'plaintext_bytes' => strlen($plaintext),
                    'sha256' => hash_final($hash),
                    'chunks' => 1,
                    'format' => self::FORMAT_SINGLE,
                ];
            }

            if ($magic !== self::MAGIC_V2) {
                throw new RuntimeException('not a sealed backup: the object has no known header');
            }

            $prefix = $read(self::NONCE_PREFIX_BYTES);

            if (strlen($prefix) !== self::NONCE_PREFIX_BYTES) {
                throw new RuntimeException('the sealed stream is truncated inside its header');
            }

            $size = $this->chunkBytes();
            $chunks = 0;
            $plaintextBytes = 0;

            while (true) {
                $header = $read(self::LENGTH_BYTES);

                if (strlen($header) !== self::LENGTH_BYTES) {
                    throw new RuntimeException('the sealed stream is truncated: it has no end marker');
                }

                $length = (int) unpack('N', $header)[1];
                $tag = $read(self::TAG_BYTES);

                if (strlen($tag) !== self::TAG_BYTES) {
                    throw new RuntimeException('the sealed stream is truncated inside a record');
                }

                $final = $length === self::FINAL_LENGTH;

                if (! $final && $length > $size) {
                    throw new RuntimeException('the sealed stream holds an oversized chunk: it is corrupt');
                }

                $ciphertext = $final ? '' : $read($length);

                if (! $final && strlen($ciphertext) !== $length) {
                    throw new RuntimeException('the sealed stream is truncated inside a chunk');
                }

                $plaintext = openssl_decrypt(
                    $ciphertext,
                    self::CIPHER,
                    $key,
                    OPENSSL_RAW_DATA,
                    $this->nonce($prefix, $chunks),
                    $tag,
                    $this->additionalData($chunks, $final),
                );

                if ($plaintext === false) {
                    throw new RuntimeException('cannot decrypt: the key is wrong or the object was modified');
                }

                if ($final) {
                    if ($plaintext !== '') {
                        throw new RuntimeException('the sealed stream has a malformed end marker');
                    }

                    break;
                }

                if (fwrite($out, $plaintext) === false) {
                    throw new RuntimeException('Cannot write the restored dump.');
                }

                $plaintextBytes += strlen($plaintext);
                $chunks++;
            }

            return [
                'bytes' => $bytes,
                'plaintext_bytes' => $plaintextBytes,
                'sha256' => hash_final($hash),
                'chunks' => $chunks,
                'format' => self::FORMAT_CHUNKED,
            ];
        } finally {
            if ($closeOut) {
                fclose($out);
            }

            if ($closeIn) {
                fclose($in);
            }
        }
    }

    /**
     * Seal a short string in memory. Chunked, so `open()` reads the same format
     * as a real dump; use the stream methods for anything large.
     */
    public function seal(string $plaintext): string
    {
        return $this->sealWith($this->requireKey(), $plaintext);
    }

    public function sealWith(string $key, string $plaintext): string
    {
        $in = fopen('php://temp', 'w+b');
        $out = fopen('php://temp', 'w+b');

        if ($in === false || $out === false) {
            throw new RuntimeException('Cannot open a temporary stream for sealing.');
        }

        fwrite($in, $plaintext);
        rewind($in);

        $this->sealStreamWith($key, $in, $out);

        rewind($out);
        $sealed = (string) stream_get_contents($out);

        fclose($in);
        fclose($out);

        return $sealed;
    }

    public function open(string $sealed): string
    {
        return $this->openWith($this->requireKey(), $sealed);
    }

    public function openWith(string $key, string $sealed): string
    {
        $in = fopen('php://temp', 'w+b');
        $out = fopen('php://temp', 'w+b');

        if ($in === false || $out === false) {
            throw new RuntimeException('Cannot open a temporary stream for opening a backup.');
        }

        fwrite($in, $sealed);
        rewind($in);

        $this->openStreamWith($key, $in, $out);

        rewind($out);
        $plaintext = (string) stream_get_contents($out);

        fclose($in);
        fclose($out);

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

    /**
     * Read up to `$length` bytes, looping over short reads, and never more.
     */
    private function readChunk(mixed $handle, int $length, string $what): string
    {
        $buffer = '';

        while (strlen($buffer) < $length && ! feof($handle)) {
            $part = fread($handle, $length - strlen($buffer));

            if ($part === false) {
                throw new RuntimeException("Cannot read {$what}.");
            }

            if ($part === '') {
                break;
            }

            $buffer .= $part;
        }

        return $buffer;
    }

    private function nonce(string $prefix, int $index): string
    {
        return $prefix . pack('N', $index);
    }

    private function additionalData(int $index, bool $final): string
    {
        return self::MAGIC_V2 . pack('N', $index) . ($final ? 'F' : 'C');
    }

    private function openSingleMessage(string $key, string $rest): string
    {
        if (strlen($rest) < self::IV_BYTES + self::TAG_BYTES) {
            throw new RuntimeException('not a sealed backup: the object is too short to hold a header');
        }

        $iv = substr($rest, 0, self::IV_BYTES);
        $tag = substr($rest, self::IV_BYTES, self::TAG_BYTES);
        $plaintext = openssl_decrypt(
            substr($rest, self::IV_BYTES + self::TAG_BYTES),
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
     * @param  resource|string  $source
     * @return array{0: mixed, 1: bool}
     */
    private function openRead(mixed $source, string $what): array
    {
        if (is_resource($source)) {
            return [$source, false];
        }

        $handle = @fopen((string) $source, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot open {$what} at {$source}.");
        }

        return [$handle, true];
    }

    /**
     * @param  resource|string  $destination
     * @return array{0: mixed, 1: bool}
     */
    private function openWrite(mixed $destination, string $what): array
    {
        if (is_resource($destination)) {
            return [$destination, false];
        }

        $handle = @fopen((string) $destination, 'wb');

        if ($handle === false) {
            throw new RuntimeException("Cannot open {$what} at {$destination}.");
        }

        return [$handle, true];
    }
}
