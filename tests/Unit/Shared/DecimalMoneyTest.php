<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use App\Shared\Domain\Decimal;
use App\Shared\Domain\Money;
use App\Shared\Support\Format;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecimalMoneyTest extends TestCase
{
    public function test_penjumlahan_tidak_kehilangan_presisi_seperti_float(): void
    {
        // 0.1 + 0.2 pada float menghasilkan 0.30000000000000004
        $this->assertSame('0.3000', Decimal::add('0.1', '0.2'));
        $this->assertSame('0.2000', Decimal::sub('0.3', '0.1'));
    }

    #[DataProvider('roundingCases')]
    public function test_pembulatan_half_up_menjauhi_nol(string $in, int $scale, string $expected): void
    {
        $this->assertSame($expected, Decimal::round($in, $scale));
    }

    /** @return array<string, array{string, int, string}> */
    public static function roundingCases(): array
    {
        return [
            'positif setengah' => ['2.5', 0, '3'],
            'negatif setengah' => ['-2.5', 0, '-3'],
            'turun' => ['2.4999', 0, '2'],
            'empat digit' => ['1.23455', 4, '1.2346'],
            'nol negatif dinormalkan' => ['-0.00001', 4, '0.0000'],
        ];
    }

    public function test_divisi_nol_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Decimal::div('1', '0');
    }

    public function test_float_dan_teks_bukan_angka_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Decimal::normalize('12,5');
    }

    public function test_money_tidak_boleh_mencampur_mata_uang(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::of('10', 'IDR')->add(Money::of('1', 'USD'));
    }

    public function test_money_aritmetika_dan_perbandingan(): void
    {
        $a = Money::of('1000000', 'idr');
        $b = Money::of('250000.50', 'IDR');
        $this->assertSame('1250000.5000', $a->add($b)->amount);
        $this->assertSame('749999.5000', $a->sub($b)->amount);
        $this->assertTrue($a->compare($b) > 0);
        $this->assertTrue($a->negate()->isNegative());
        $this->assertSame('IDR', $a->currency);
        $this->assertTrue(Money::zero('IDR')->isZero());
    }

    public function test_kode_mata_uang_harus_iso_4217(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::of('1', 'RUPIAH');
    }

    public function test_format_rupiah_indonesia(): void
    {
        $this->assertSame('Rp 1.250.000', Format::money('1250000.0000', 'IDR'));
        $this->assertSame('Rp 0', Format::money('-0.4', 'IDR'), 'nol negatif tidak ditampilkan dengan tanda minus');
        $this->assertSame('USD 1.234,50', Format::money('1234.5', 'USD'));
        $this->assertSame('-Rp 5.000', Format::money('-5000', 'IDR'));
    }
}
