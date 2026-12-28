<?php

namespace App\Support\Auth;

/**
 * RFC 6238 TOTP (HMAC-SHA1, 6 digits, 30 s step) with a base32 secret, as
 * read by Google Authenticator, Microsoft Authenticator, Authy, 1Password.
 */
final class Totp
{
    public const DIGITS = 6;

    public const PERIOD = 30;

    /** Steps accepted either side of now, for clock drift. */
    public const WINDOW = 1;

    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new 160-bit secret, base32 encoded (32 characters). */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** The code for a time-step. */
    public static function at(string $secret, int $step): string
    {
        return self::hotp(self::base32Decode($secret), $step);
    }

    /** HOTP over a raw binary key (RFC 4226 dynamic truncation). */
    public static function hotp(string $key, int $counter, int $digits = self::DIGITS, string $algo = 'sha1'): string
    {
        $hash = hash_hmac($algo, pack('J', $counter), $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function stepFor(int $timestamp): int
    {
        return intdiv($timestamp, self::PERIOD);
    }

    /**
     * The time-step $code matches within the window and after $lastStep, or
     * null. The caller stores the returned step so the code can't be reused.
     */
    public static function verify(string $secret, string $code, ?int $lastStep = null, ?int $timestamp = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (! preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return null;
        }

        $now = self::stepFor($timestamp ?? time());
        $matched = null;

        // Check every candidate (no early exit) so timing doesn't reveal which step matched.
        for ($step = $now - self::WINDOW; $step <= $now + self::WINDOW; $step++) {
            if (hash_equals(self::at($secret, $step), $code) && ($lastStep === null || $step > $lastStep)) {
                $matched = $step;
            }
        }

        return $matched;
    }

    public static function otpauthUrl(string $secret, string $label, string $issuer): string
    {
        return 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(rtrim(preg_replace('/\s+/', '', $encoded), '='));

        $bits = '';
        foreach (str_split($encoded) as $char) {
            $index = strpos(self::BASE32, $char);
            if ($index === false) {
                throw new \InvalidArgumentException('Invalid base32 secret.');
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
