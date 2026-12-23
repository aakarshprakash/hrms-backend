<?php

namespace Tests\Unit;

use App\Support\Auth\Totp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    /** RFC 6238 Appendix B, SHA1 key "12345678901234567890", 8 digits. */
    public static function rfcVectors(): array
    {
        return [
            [59, '94287082'],
            [1111111109, '07081804'],
            [1111111111, '14050471'],
            [1234567890, '89005924'],
            [2000000000, '69279037'],
            [20000000000, '65353130'],
        ];
    }

    #[DataProvider('rfcVectors')]
    public function test_matches_rfc_6238_sha1_vectors(int $time, string $expected): void
    {
        $this->assertSame($expected, Totp::hotp('12345678901234567890', Totp::stepFor($time), 8));
    }

    public function test_six_digit_code_verifies_within_window_and_returns_its_step(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');

        $this->assertSame(1, Totp::verify($secret, '287082', null, 59));
        $this->assertSame(1, Totp::verify($secret, '287082', null, 59 + 30)); // one step late
        $this->assertNull(Totp::verify($secret, '287082', null, 59 + 90));    // outside the window
        $this->assertNull(Totp::verify($secret, '000000', null, 59));
        $this->assertNull(Totp::verify($secret, 'abcdef', null, 59));
    }

    public function test_code_at_or_before_the_last_used_step_is_rejected(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');

        $this->assertNull(Totp::verify($secret, '287082', 1, 59));
        $this->assertNull(Totp::verify($secret, '287082', 2, 59));
    }

    public function test_secret_is_160_bits_of_base32_and_round_trips(): void
    {
        $secret = Totp::generateSecret();

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertSame(20, strlen(Totp::base32Decode($secret)));
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', Totp::base32Encode('12345678901234567890'));
    }

    public function test_otpauth_url_carries_issuer_and_parameters(): void
    {
        $url = Totp::otpauthUrl('JBSWY3DPEHPK3PXP', 'Acme:a%40b.com', 'PeopleNex');

        $this->assertStringStartsWith('otpauth://totp/Acme:a%40b.com?secret=JBSWY3DPEHPK3PXP&issuer=PeopleNex', $url);
        $this->assertStringContainsString('digits=6', $url);
        $this->assertStringContainsString('period=30', $url);
    }
}
