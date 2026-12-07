<?php

namespace Modules\Auth\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Time-based one-time passwords (RFC 6238) with no extra dependency.
 *
 * The secret is 160 random bits base32-encoded, the code is the standard
 * 6-digit / 30-second HMAC-SHA1 derivation every authenticator app speaks, and
 * the recovery codes are single-use and stored only as hashes.
 */
class TwoFactorService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD = 30;

    private const DIGITS = 6;

    private const RECOVERY_CODE_COUNT = 8;

    /** How long a passed challenge covers further money actions. */
    public function stepUpMinutes(): int
    {
        return (int) config('auth.two_factor.step_up_minutes', 15);
    }

    public function generateSecret(): string
    {
        return $this->base32Encode(random_bytes(20));
    }

    /** The code a given secret produces at a given moment (exposed for tests). */
    public function code(string $secret, ?int $timestamp = null): string
    {
        $counter = intdiv($timestamp ?? time(), self::PERIOD);
        $binary = pack('N*', 0) . pack('N*', $counter);
        $hash = hash_hmac('sha1', $binary, $this->base32Decode($secret), true);

        $offset = ord($hash[19]) & 0x0F;
        $value = (
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF)
        ) % (10 ** self::DIGITS);

        return str_pad((string) $value, self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** One period of tolerance on either side covers clock drift. */
    public function verify(string $secret, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\s+/', '', $code);

        if (! preg_match('/^\d{6}$/', (string) $code)) {
            return false;
        }

        $now = time();

        for ($offset = -$window; $offset <= $window; $offset++) {
            $expected = $this->code($secret, $now + ($offset * self::PERIOD));

            if (hash_equals($expected, $code)) {
                return true;
            }
        }

        return false;
    }

    public function provisioningUri(User $user, string $secret): string
    {
        $issuer = config('app.name', 'Zenvex');
        $label = rawurlencode($issuer . ':' . $user->email);

        return sprintf(
            'otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            $label,
            $secret,
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD,
        );
    }

    /**
     * Stage a new secret. Nothing is enforced until confirm() succeeds, so a
     * half-finished enrolment cannot lock the account out.
     *
     * @return array{secret: string, uri: string, recovery_codes: array<int, string>}
     */
    public function enrol(User $user): array
    {
        $secret = $this->generateSecret();
        $codes = $this->recoveryCodes();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => array_map(fn (string $code) => Hash::make($code), $codes),
            'two_factor_confirmed_at' => null,
            'two_factor_verified_at' => null,
        ])->save();

        return [
            'secret' => $secret,
            'uri' => $this->provisioningUri($user, $secret),
            'recovery_codes' => $codes,
        ];
    }

    /**
     * Turn the staged secret on, but only once the user proves an authenticator
     * has it.
     */
    public function confirm(User $user, string $code): bool
    {
        if (! $user->two_factor_secret || ! $this->verify($user->two_factor_secret, $code)) {
            return false;
        }

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();

        return true;
    }

    /**
     * Accept either a TOTP or an unused recovery code (which is then burnt).
     */
    public function verifyAttempt(User $user, string $code): bool
    {
        if (! $user->two_factor_secret) {
            return false;
        }

        if ($this->verify($user->two_factor_secret, $code)) {
            return true;
        }

        return $this->consumeRecoveryCode($user, $code);
    }

    public function consumeRecoveryCode(User $user, string $code): bool
    {
        $candidates = (array) ($user->two_factor_recovery_codes ?? []);

        foreach ($candidates as $index => $hash) {
            if (Hash::check(strtoupper(trim($code)), $hash)) {
                unset($candidates[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($candidates)])->save();

                return true;
            }
        }

        return false;
    }

    public function isEnabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null;
    }

    /**
     * Does a recent challenge cover this request?
     *
     * `$notBefore` is the current token's creation time: a confirmation only
     * counts for the session that answered it, so signing out and back in with a
     * stolen password does not inherit an open window.
     */
    public function isRecentlyVerified(User $user, $notBefore = null): bool
    {
        if (! $user->two_factor_verified_at) {
            return false;
        }

        if ($notBefore && $user->two_factor_verified_at->lt($notBefore)) {
            return false;
        }

        return $user->two_factor_verified_at->gt(now()->subMinutes($this->stepUpMinutes()));
    }

    public function markVerified(User $user): void
    {
        $user->forceFill(['two_factor_verified_at' => now()])->save();
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_verified_at' => null,
        ])->save();
    }

    /** @return array<int, string> */
    private function recoveryCodes(): array
    {
        $codes = [];

        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $codes[] = strtoupper(Str::random(4) . '-' . Str::random(4));
        }

        return $codes;
    }

    private function base32Encode(string $bytes): string
    {
        $bits = '';
        $encoded = '';

        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        foreach (str_split($bits, 5) as $chunk) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $encoded .= self::ALPHABET[bindec($chunk)];
        }

        return $encoded;
    }

    private function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded));
        $bits = '';

        foreach (str_split($encoded) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';

        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $bytes .= chr(bindec($byte));
            }
        }

        return $bytes;
    }
}
