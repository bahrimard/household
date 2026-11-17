<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use App\Modules\Assets\Domain\DisposalCalculator;
use App\Modules\Assets\Domain\Money;
use App\Modules\Assets\Domain\OwnershipRules;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use PHPUnit\Framework\TestCase;

final class DisposalAndOwnershipTest extends TestCase
{
    /** @param  list<array{role: string, debit: string, credit: string}>  $lines */
    private function assertBalanced(array $lines): void
    {
        $d = '0.0000';
        $c = '0.0000';
        foreach ($lines as $l) {
            $d = Decimal::add($d, $l['debit']);
            $c = Decimal::add($c, $l['credit']);
        }
        $this->assertSame($d, $c, 'jurnal pelepasan harus seimbang');
    }

    /** @param  list<array{role: string, debit: string, credit: string}>  $lines */
    private function roles(array $lines): array
    {
        return array_column($lines, 'role');
    }

    public function test_pelepasan_dengan_laba(): void
    {
        // Biaya 15jt, akumulasi 5,4jt (nilai buku 9,6jt), dijual 11jt tanpa biaya: laba 1,4jt.
        $r = DisposalCalculator::compute('15000000', '5400000', '11000000');

        $this->assertSame('9600000.0000', $r['book_value']);
        $this->assertSame('1400000.0000', $r['gain_loss']);
        $this->assertSame(['proceeds', 'accumulated', 'asset', 'gain'], $this->roles($r['lines']));
        $this->assertBalanced($r['lines']);
    }

    public function test_pelepasan_dengan_rugi(): void
    {
        $r = DisposalCalculator::compute('15000000', '5400000', '8000000');

        $this->assertSame('-1600000.0000', $r['gain_loss']);
        $this->assertSame(['proceeds', 'accumulated', 'loss', 'asset'], $this->roles($r['lines']));
        $this->assertBalanced($r['lines']);
        $this->assertSame('1600000.0000', collect($r['lines'])->firstWhere('role', 'loss')['debit']);
    }

    public function test_pelepasan_impas_tidak_membuat_baris_laba_rugi(): void
    {
        $r = DisposalCalculator::compute('15000000', '5400000', '9600000');

        $this->assertSame('0.0000', $r['gain_loss']);
        $this->assertSame(['proceeds', 'accumulated', 'asset'], $this->roles($r['lines']));
        $this->assertBalanced($r['lines']);
    }

    public function test_biaya_penjualan_mengurangi_hasil_bersih_dan_laba(): void
    {
        $r = DisposalCalculator::compute('15000000', '5400000', '10000000', '500000');

        $this->assertSame('9500000.0000', $r['net_proceeds']);
        $this->assertSame('-100000.0000', $r['gain_loss']);
        $this->assertBalanced($r['lines']);
    }

    public function test_dihapuskan_tanpa_hasil_seluruh_nilai_buku_menjadi_rugi(): void
    {
        $r = DisposalCalculator::compute('1000', '400', '0');

        $this->assertSame('-600.0000', $r['gain_loss']);
        $this->assertSame(['accumulated', 'loss', 'asset'], $this->roles($r['lines']));
        $this->assertBalanced($r['lines']);
    }

    public function test_aset_tanpa_penyusutan_tidak_punya_baris_akumulasi(): void
    {
        $r = DisposalCalculator::compute('500000000', '0', '600000000');

        $this->assertSame(['proceeds', 'asset', 'gain'], $this->roles($r['lines']));
        $this->assertBalanced($r['lines']);
    }

    public function test_biaya_jual_melebihi_harga_dan_akumulasi_melebihi_biaya_ditolak(): void
    {
        foreach ([['1000', '0', '100', '200'], ['1000', '1500', '0', '0']] as [$cost, $acc, $proceeds, $costs]) {
            try {
                DisposalCalculator::compute($cost, $acc, $proceeds, $costs);
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_kepemilikan_harus_100_persen_tanpa_duplikat(): void
    {
        $ok = OwnershipRules::normalize([['person_id' => 'a', 'percent' => '60'], ['person_id' => 'b', 'percent' => '40.0000']]);
        $this->assertSame([['person_id' => 'a', 'percent' => '60.0000'], ['person_id' => 'b', 'percent' => '40.0000']], $ok);
        $this->assertSame([], OwnershipRules::normalize([]));

        foreach ([
            [['person_id' => 'a', 'percent' => '60'], ['person_id' => 'b', 'percent' => '39.99']],
            [['person_id' => 'a', 'percent' => '50'], ['person_id' => 'a', 'percent' => '50']],
            [['person_id' => 'a', 'percent' => '0'], ['person_id' => 'b', 'percent' => '100']],
            [['person_id' => 'a', 'percent' => '101']],
            [['person_id' => 'a', 'percent' => 'abc']],
            [['person_id' => '', 'percent' => '100']],
        ] as $case) {
            try {
                OwnershipRules::normalize($case);
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_parsing_uang_dan_pembulatan_ke_atas(): void
    {
        $this->assertSame('1234.5000', Money::parse('1234.5'));
        $this->assertSame('10.0000', Money::parse(10));
        $this->assertSame('10210526.3200', Money::ceil('10210526.3157894'));
        $this->assertSame('5.0000', Money::ceil('5.0000'));
        $this->assertSame('12.5000', Money::percent('12.5'));

        foreach (['-1', '1e5', 'abc', '1.23456', ''] as $bad) {
            try {
                Money::parse($bad);
                $this->fail("seharusnya ditolak: {$bad}");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(DomainRuleViolation::class);
        Money::parsePositive('0');
    }
}
