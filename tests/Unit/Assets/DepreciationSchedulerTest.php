<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use App\Modules\Assets\Domain\BookValueCalculator;
use App\Modules\Assets\Domain\DepreciationMethod;
use App\Modules\Assets\Domain\DepreciationPeriod;
use App\Modules\Assets\Domain\DepreciationScheduler;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DepreciationSchedulerTest extends TestCase
{
    /** @param  list<DepreciationPeriod>  $periods */
    private function total(array $periods): string
    {
        $sum = '0.0000';
        foreach ($periods as $p) {
            $sum = Decimal::add($sum, $p->amount);
        }

        return $sum;
    }

    public function test_garis_lurus_contoh_prd_laptop_15_juta_5_tahun(): void
    {
        $periods = DepreciationScheduler::generate('15000000', '1500000', 60, '2024-01-01');

        $this->assertCount(60, $periods);
        $this->assertSame('225000.0000', $periods[0]->amount);   // 2,7 juta per tahun / 12
        $this->assertSame('225000.0000', $periods[59]->amount);
        $this->assertSame('13500000.0000', $this->total($periods));
        $this->assertSame('1500000.0000', $periods[59]->bookValueAfter);

        // Setelah 2 tahun: akumulasi Rp5.400.000, nilai buku Rp9.600.000 (PRD §7.3).
        $at = BookValueCalculator::at('15000000', $periods, '2025-12-31');
        $this->assertSame('5400000.0000', $at['accumulated']);
        $this->assertSame('9600000.0000', $at['book_value']);
    }

    public function test_sisa_pembulatan_dibebankan_pada_bulan_terakhir_sehingga_total_tepat(): void
    {
        $periods = DepreciationScheduler::generate('10000', '0', 3, '2024-01-10');

        $this->assertSame('3333.3333', $periods[0]->amount);
        $this->assertSame('3333.3333', $periods[1]->amount);
        $this->assertSame('3333.3334', $periods[2]->amount);     // menyerap sisa
        $this->assertSame('10000.0000', $this->total($periods));
        $this->assertSame('0.0000', $periods[2]->bookValueAfter);
    }

    public function test_bulan_pertama_dan_terakhir_memakai_batas_bulan_kalender(): void
    {
        $periods = DepreciationScheduler::generate('1200', '0', 12, '2024-01-15');

        $this->assertSame('2024-01-15', $periods[0]->periodStart);  // mulai di tengah bulan
        $this->assertSame('2024-01-31', $periods[0]->periodEnd);
        $this->assertSame('2024-02-01', $periods[1]->periodStart);
        $this->assertSame('2024-02-29', $periods[1]->periodEnd);    // tahun kabisat
        $this->assertSame('2024-12-31', $periods[11]->periodEnd);
        $this->assertSame(12, $periods[11]->number);
    }

    public function test_umur_satu_bulan_menghasilkan_satu_periode_penuh(): void
    {
        $periods = DepreciationScheduler::generate('5000', '1000', 1, '2024-05-31');

        $this->assertCount(1, $periods);
        $this->assertSame('4000.0000', $periods[0]->amount);
        $this->assertSame('1000.0000', $periods[0]->bookValueAfter);
        $this->assertSame('2024-05-31', $periods[0]->periodEnd);
    }

    public function test_biaya_sama_dengan_residu_tidak_menghasilkan_jadwal(): void
    {
        $this->assertSame([], DepreciationScheduler::generate('5000', '5000', 24, '2024-01-01'));
    }

    /** @return array<string, array{0: string, 1: string, 2: int, 3: DepreciationMethod, 4: ?string}> */
    public static function metode(): array
    {
        return [
            'garis lurus' => ['15000000', '1500000', 60, DepreciationMethod::StraightLine, null],
            'saldo menurun' => ['15000000', '1500000', 60, DepreciationMethod::DecliningBalance, null],
            'saldo menurun faktor 1,25' => ['8000000', '0', 36, DepreciationMethod::DecliningBalance, '1.25'],
            'saldo menurun ganda' => ['15000000', '1500000', 60, DepreciationMethod::DoubleDeclining, null],
            'ganda residu nol' => ['100000', '0', 48, DepreciationMethod::DoubleDeclining, null],
            'ganda umur pendek' => ['999999.99', '99999.99', 7, DepreciationMethod::DoubleDeclining, null],
            'saldo menurun umur 2 bulan' => ['1000', '100', 2, DepreciationMethod::DecliningBalance, null],
            'garis lurus pecahan' => ['7777.77', '123.45', 11, DepreciationMethod::StraightLine, null],
        ];
    }

    #[DataProvider('metode')]
    public function test_total_sama_dengan_biaya_dikurangi_residu_dan_tidak_pernah_melewati_residu(string $cost, string $salvage, int $life, DepreciationMethod $method, ?string $factor): void
    {
        $periods = DepreciationScheduler::generate($cost, $salvage, $life, '2024-03-20', $method, $factor);

        $this->assertCount($life, $periods);
        $this->assertSame(Decimal::sub(Decimal::normalize($cost), Decimal::normalize($salvage)), $this->total($periods));
        $previous = Decimal::normalize($cost);
        foreach ($periods as $p) {
            $this->assertGreaterThanOrEqual(0, Decimal::cmp($p->amount, '0'), 'jumlah tidak boleh negatif');
            $this->assertGreaterThanOrEqual(0, Decimal::cmp($p->bookValueAfter, $salvage), 'nilai buku tidak boleh di bawah residu');
            $this->assertLessThanOrEqual(0, Decimal::cmp($p->bookValueAfter, $previous), 'nilai buku tidak boleh naik');
            $previous = $p->bookValueAfter;
        }
        $this->assertSame(Decimal::normalize($salvage), $periods[$life - 1]->bookValueAfter, 'nilai buku akhir tepat = residu');
    }

    public function test_saldo_menurun_menyusutkan_lebih_besar_di_awal_daripada_garis_lurus(): void
    {
        $sl = DepreciationScheduler::generate('15000000', '1500000', 60, '2024-01-01');
        $db = DepreciationScheduler::generate('15000000', '1500000', 60, '2024-01-01', DepreciationMethod::DecliningBalance);
        $ddb = DepreciationScheduler::generate('15000000', '1500000', 60, '2024-01-01', DepreciationMethod::DoubleDeclining);

        $this->assertGreaterThan(0, Decimal::cmp($db[0]->amount, $sl[0]->amount));
        $this->assertGreaterThan(0, Decimal::cmp($ddb[0]->amount, $db[0]->amount));
        // Bulan pertama saldo menurun ganda = biaya x 2 / umur (bulan) = 15.000.000 x 2 / 60 = 500.000.
        $this->assertSame('500000.0000', $ddb[0]->amount);
        // Bulan pertama saldo menurun (faktor 1,5) = 15.000.000 x 1,5 / 60 = 375.000.
        $this->assertSame('375000.0000', $db[0]->amount);
        // Nilai buku setelah 12 bulan lebih rendah pada saldo menurun dibanding garis lurus.
        $this->assertLessThan(0, Decimal::cmp($ddb[11]->bookValueAfter, $sl[11]->bookValueAfter));
    }

    public function test_peralihan_ke_garis_lurus_mencegah_lonjakan_di_bulan_terakhir(): void
    {
        $ddb = DepreciationScheduler::generate('15000000', '1500000', 60, '2024-01-01', DepreciationMethod::DoubleDeclining);
        $last = $ddb[59]->amount;
        $secondLast = $ddb[58]->amount;

        // Bulan terakhir hanya menyerap sisa pembulatan, bukan sisa besar dari peluruhan eksponensial.
        $this->assertLessThan(0, Decimal::cmp(Decimal::abs(Decimal::sub($last, $secondLast)), '1.0000'));
    }

    public function test_nilai_buku_pada_tanggal_hanya_menghitung_periode_yang_sudah_berakhir(): void
    {
        $periods = DepreciationScheduler::generate('1200', '0', 12, '2024-01-01');

        $this->assertSame('0.0000', BookValueCalculator::accumulatedAt($periods, '2024-01-30'));
        $this->assertSame('100.0000', BookValueCalculator::accumulatedAt($periods, '2024-01-31'));
        $this->assertSame('1200.0000', BookValueCalculator::accumulatedAt($periods, '2030-01-01'));
        $this->assertSame('1100.0000', BookValueCalculator::at('1200', $periods, '2024-01-31')['book_value']);
    }

    public function test_masukan_tidak_valid_ditolak(): void
    {
        foreach ([
            ['100', '200', 12, '2024-01-01'],      // residu > biaya
            ['100', '10', 0, '2024-01-01'],        // umur 0
            ['100', '10', 1201, '2024-01-01'],     // umur terlalu panjang
            ['100', '10', 12, '2024-13-45'],       // tanggal buruk
            ['-1', '0', 12, '2024-01-01'],         // biaya negatif
        ] as [$cost, $salvage, $life, $date]) {
            try {
                DepreciationScheduler::generate($cost, $salvage, $life, $date);
                $this->fail("seharusnya ditolak: {$cost}/{$salvage}/{$life}/{$date}");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(DomainRuleViolation::class);
        DepreciationScheduler::generate('100', '0', 12, '2024-01-01', DepreciationMethod::DecliningBalance, '9.5');
    }
}
