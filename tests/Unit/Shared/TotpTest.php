<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use App\Modules\Identity\Application\Mfa\Totp;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    /** Rahasia uji RFC 6238 ("12345678901234567890") dalam base32. */
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function test_vektor_rfc_6238(): void
    {
        // RFC 6238 Appendix B (SHA1), 6 digit terakhir dari kode 8 digit.
        $this->assertSame('287082', Totp::code(self::SECRET, 59));
        $this->assertSame('081804', Totp::code(self::SECRET, 1111111109));
        $this->assertSame('050471', Totp::code(self::SECRET, 1111111111));
        $this->assertSame('005924', Totp::code(self::SECRET, 1234567890));
    }

    public function test_verifikasi_dengan_toleransi_selisih_jam(): void
    {
        $now = 1700000000;
        $code = Totp::code(self::SECRET, $now);
        $this->assertTrue(Totp::verify(self::SECRET, $code, 1, $now));
        $this->assertTrue(Totp::verify(self::SECRET, $code, 1, $now + 30));
        $this->assertFalse(Totp::verify(self::SECRET, $code, 1, $now + 120));
        $this->assertFalse(Totp::verify(self::SECRET, '12345', 1, $now));
        $this->assertFalse(Totp::verify(self::SECRET, 'abcdef', 1, $now));
    }

    public function test_base32_bolak_balik(): void
    {
        $raw = random_bytes(20);
        $this->assertSame($raw, Totp::base32Decode(Totp::base32Encode($raw)));
    }
}
