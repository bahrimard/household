<?php

declare(strict_types=1);

namespace Tests\Unit\Accounting;

use App\Modules\Accounting\Domain\ImportParsing;
use App\Modules\Accounting\Domain\Periodicity;
use App\Modules\Accounting\Domain\ReportPeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportParsingTest extends TestCase
{
    /** @return array<string, array{string, ?string}> */
    public static function amounts(): array
    {
        return [
            'polos' => ['1500000', '1500000.0000'],
            'desimal titik' => ['1500.5', '1500.5000'],
            'format Indonesia' => ['1.500.000,50', '1500000.5000'],
            'format internasional' => ['1,500,000.50', '1500000.5000'],
            'ribuan titik tunggal' => ['1.500', '1500.0000'],
            'nol desimal' => ['0.500', '0.5000'],
            'rupiah' => ['Rp 2.000.000', '2000000.0000'],
            'negatif' => ['-250.000', '-250000.0000'],
            'kurung akuntansi' => ['(1.000)', '-1000.0000'],
            'koma desimal' => ['12,5', '12.5000'],
            'sampah' => ['abc', null],
            'kosong' => ['', null],
            'dua desimal titik koma salah' => ['1.2.3,4,5', null],
        ];
    }

    #[DataProvider('amounts')]
    public function test_parse_jumlah(string $input, ?string $expected): void
    {
        $this->assertSame($expected, ImportParsing::amount($input));
    }

    public function test_parse_tanggal(): void
    {
        $this->assertSame('2026-03-05', ImportParsing::date('2026-03-05'));
        $this->assertSame('2026-03-05', ImportParsing::date('05/03/2026'));
        $this->assertSame('2026-03-05', ImportParsing::date('5-3-2026'));
        $this->assertNull(ImportParsing::date('31/02/2026'));
        $this->assertNull(ImportParsing::date('bukan tanggal'));
        $this->assertNull(ImportParsing::date(''));
    }

    public function test_parse_tipe_dan_hash_duplikat_stabil(): void
    {
        $this->assertSame('income', ImportParsing::type('Pemasukan'));
        $this->assertSame('expense', ImportParsing::type(' KELUAR '));
        $this->assertNull(ImportParsing::type('lain'));

        $a = ImportParsing::hash('2026-03-05', '1500.5', '  Belanja   Bulanan ', 'BCA');
        $b = ImportParsing::hash('2026-03-05', '1500.5000', 'belanja bulanan', 'bca');
        $this->assertSame($a, $b);
        $this->assertNotSame($a, ImportParsing::hash('2026-03-05', '-1500.5', 'belanja bulanan', 'bca'));
    }

    public function test_kemunculan_berulang_menjaga_tanggal_jangkar(): void
    {
        $this->assertSame('2026-01-31', Periodicity::occurrence('2026-01-31', 'monthly', 1, 0));
        $this->assertSame('2026-02-28', Periodicity::occurrence('2026-01-31', 'monthly', 1, 1));
        $this->assertSame('2026-03-31', Periodicity::occurrence('2026-01-31', 'monthly', 1, 2));
        $this->assertSame('2028-02-29', Periodicity::occurrence('2024-02-29', 'yearly', 4, 1));
        $this->assertSame('2026-01-15', Periodicity::occurrence('2026-01-01', 'weekly', 2, 1));
        $this->assertSame('2026-01-04', Periodicity::occurrence('2026-01-01', 'daily', 3, 1));
        $this->assertSame('2026-04-30', Periodicity::occurrence('2026-01-31', 'monthly', 3, 1));
    }

    public function test_kemunculan_pertama_setelah_tanggal_dan_batas_akhir(): void
    {
        $this->assertSame('2026-03-10', Periodicity::firstOnOrAfter('2026-01-10', 'monthly', 1, '2026-03-01'));
        $this->assertSame('2026-03-10', Periodicity::firstOnOrAfter('2026-01-10', 'monthly', 1, '2026-03-10'));
        $this->assertNull(Periodicity::firstOnOrAfter('2026-01-10', 'monthly', 1, '2026-03-11', '2026-03-10'));
    }

    public function test_rentang_laporan_harian_mingguan_bulanan_tahunan_kustom(): void
    {
        $day = ReportPeriod::resolve('daily', '2026-03-05');
        $this->assertSame(['2026-03-05', '2026-03-05'], [$day->from, $day->to]);

        $week = ReportPeriod::resolve('weekly', '2026-03-05'); // Kamis
        $this->assertSame(['2026-03-02', '2026-03-08'], [$week->from, $week->to]);

        $month = ReportPeriod::resolve('monthly', '2026-02-10');
        $this->assertSame(['2026-02-01', '2026-02-28'], [$month->from, $month->to]);

        $year = ReportPeriod::resolve('yearly', '2026-07-01');
        $this->assertSame(['2026-01-01', '2026-12-31'], [$year->from, $year->to]);

        $custom = ReportPeriod::resolve('custom', null, '2026-01-10', '2026-02-20');
        $this->assertSame(['2026-01-10', '2026-02-20'], [$custom->from, $custom->to]);

        $this->assertSame(['2026-01-01', '2026-01-31'], [$month->previous()->from, $month->previous()->to]);

        $this->expectException(\InvalidArgumentException::class);
        ReportPeriod::resolve('custom', null, '2026-02-20', '2026-01-10');
    }
}
