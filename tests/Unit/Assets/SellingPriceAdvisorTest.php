<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use App\Modules\Assets\Domain\DepreciationScheduler;
use App\Modules\Assets\Domain\MarketValueEstimator;
use App\Modules\Assets\Domain\PricingPolicy;
use App\Modules\Assets\Domain\SellingPriceAdvice;
use App\Modules\Assets\Domain\SellingPriceAdvisor;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use PHPUnit\Framework\TestCase;

final class SellingPriceAdvisorTest extends TestCase
{
    /** Laptop PRD §7.3: 15 juta, residu 1,5 juta, 5 tahun garis lurus; ditanya setelah 2 tahun. */
    private function laptop(PricingPolicy $policy = PricingPolicy::BookValue, ?string $marketAmount = null, ?string $marketDate = null, string $fee = '0', string $fixed = '0', string $margin = '0', ?string $custom = null, string $maintenance = '0'): SellingPriceAdvice
    {
        return SellingPriceAdvisor::advise(
            acquisitionCost: '15000000', acquisitionDate: '2024-01-01',
            schedule: DepreciationScheduler::generate('15000000', '1500000', 60, '2024-01-01'),
            asOf: '2025-12-31', annualMarketDecayPercent: '25', conditionFactor: '0.85',
            latestMarketAmount: $marketAmount, latestMarketDate: $marketDate,
            policy: $policy, customTarget: $custom, sellingFeePercent: $fee, fixedSellingCosts: $fixed,
            negotiationMarginPercent: $margin, maintenanceTotal: $maintenance,
        );
    }

    public function test_nilai_buku_dan_estimasi_nilai_pasar_adalah_dua_angka_berbeda(): void
    {
        $advice = $this->laptop();

        $this->assertSame('9600000.0000', $advice->bookValue);
        $this->assertSame('5400000.0000', $advice->accumulatedDepreciation);
        $this->assertNotSame($advice->bookValue, $advice->estimatedMarketValue);
        $this->assertSame(MarketValueEstimator::BASIS_COST_CURVE, $advice->marketBasis);
        // 15jt x (1 - 0,25/12)^24 x 0,85 ~ 7,69 jt: jauh di bawah nilai buku 9,6 jt.
        $this->assertGreaterThan(0, Decimal::cmp($advice->estimatedMarketValue, '7700000'));
        $this->assertLessThan(0, Decimal::cmp($advice->estimatedMarketValue, '8000000'));
        $this->assertContains('Nilai buku adalah angka akuntansi dari penyusutan, bukan harga pasar.', $advice->notes);
    }

    public function test_kebijakan_pemulihan_nilai_buku_tanpa_biaya_jual_sama_dengan_nilai_buku(): void
    {
        $advice = $this->laptop();

        $this->assertSame($advice->bookValue, $advice->targetRecoveryValue);
        $this->assertSame('9600000.0000', $advice->recommendedMinimumPrice);
        $this->assertSame('0.0000', $advice->expectedGainLossAtMinimum);
    }

    public function test_rumus_harga_minimum_memperhitungkan_fee_biaya_tetap_dan_margin(): void
    {
        // (9.600.000 + 100.000) / (1 - 0,05) = 10.210.526,3157... → dibulatkan KE ATAS 10.210.526,32
        $advice = $this->laptop(fee: '5', fixed: '100000', margin: '10');

        $this->assertSame('10210526.3200', $advice->recommendedMinimumPrice);
        // 10.210.526,32 / 0,9 = 11.345.029,24 (dibulatkan ke atas)
        $this->assertSame('11345029.2500', $advice->suggestedListingPrice);
        // Hasil bersih di harga minimum >= target (tidak pernah kurang akibat pembulatan).
        $net = SellingPriceAdvisor::netProceeds($advice->recommendedMinimumPrice, '5', '100000');
        $this->assertGreaterThanOrEqual(0, Decimal::cmp($net, '9600000'));
        $this->assertGreaterThanOrEqual(0, Decimal::cmp($advice->gainLossAt($advice->recommendedMinimumPrice), '0'));
    }

    public function test_laba_rugi_akuntansi_pada_harga_tertentu(): void
    {
        $advice = $this->laptop(fee: '5', fixed: '100000');

        // Jual 10.000.000: bersih 10.000.000 - 500.000 - 100.000 = 9.400.000 -> rugi 200.000 terhadap nilai buku 9,6 jt.
        $this->assertSame('-200000.0000', $advice->gainLossAt('10000000'));
        // Jual 12.000.000: bersih 11.300.000 -> laba 1.700.000.
        $this->assertSame('1700000.0000', $advice->gainLossAt('12000000'));
    }

    public function test_kebijakan_lain_menghasilkan_target_berbeda(): void
    {
        $this->assertSame('15000000.0000', $this->laptop(PricingPolicy::AcquisitionCost)->targetRecoveryValue);
        $this->assertSame('15750000.0000', $this->laptop(PricingPolicy::OwnershipCost, maintenance: '750000')->targetRecoveryValue);
        $this->assertSame('8888000.0000', $this->laptop(PricingPolicy::Custom, custom: '8888000')->targetRecoveryValue);

        $market = $this->laptop(PricingPolicy::MarketValue);
        $this->assertSame($market->estimatedMarketValue, $market->targetRecoveryValue);
        $this->assertNotSame($market->bookValue, $market->recommendedMinimumPrice);
    }

    public function test_valuasi_pasar_terakhir_dipeluruh_dan_dipakai_sebagai_dasar(): void
    {
        // Valuasi 8.000.000 pada 2025-06-30; 6 bulan kemudian: 8jt x (1 - 0,25/12)^6.
        $advice = $this->laptop(marketAmount: '8000000', marketDate: '2025-06-30');

        $this->assertSame(MarketValueEstimator::BASIS_VALUATION, $advice->marketBasis);
        $this->assertSame('2025-06-30', $advice->marketReferenceDate);
        $this->assertGreaterThan(0, Decimal::cmp($advice->estimatedMarketValue, '6900000'));
        $this->assertLessThan(0, Decimal::cmp($advice->estimatedMarketValue, '8000000'));
        $this->assertNotSame($advice->bookValue, $advice->estimatedMarketValue);
    }

    public function test_peluruhan_nol_untuk_tanah_tidak_mengubah_nilai(): void
    {
        $result = MarketValueEstimator::estimate('500000000', '2020-01-01', '2026-01-01', '0');

        $this->assertSame('500000000.0000', $result['value']);
        $this->assertSame(72, $result['months']);
    }

    public function test_peluruhan_tidak_pernah_menghasilkan_nilai_negatif(): void
    {
        $result = MarketValueEstimator::estimate('1000', '1990-01-01', '2026-01-01', '100');

        $this->assertSame('0.0000', $result['value']);
    }

    public function test_peringatan_bila_harga_minimum_di_atas_estimasi_pasar(): void
    {
        $advice = $this->laptop(PricingPolicy::AcquisitionCost);

        $this->assertTrue(collect($advice->notes)->contains(fn (string $n) => str_contains($n, 'lebih tinggi dari estimasi nilai pasar')));
    }

    public function test_persentase_buruk_dan_target_kustom_kosong_ditolak(): void
    {
        $this->expectException(DomainRuleViolation::class);
        $this->laptop(fee: '100');
    }

    public function test_target_kustom_wajib_untuk_kebijakan_kustom(): void
    {
        $this->expectException(DomainRuleViolation::class);
        $this->laptop(PricingPolicy::Custom);
    }
}
