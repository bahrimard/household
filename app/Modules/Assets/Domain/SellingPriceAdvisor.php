<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;

/**
 * Asisten harga jual minimum (PRD §7.3, §7.4). Memisahkan TIGA konsep yang tidak boleh dicampur:
 *
 *  A. Nilai buku akuntansi      = biaya - akumulasi penyusutan menurut jadwal (BookValueCalculator).
 *  B. Estimasi nilai pasar      = perkiraan harga pasar saat ini (MarketValueEstimator): valuasi pasar terakhir yang
 *                                 dipeluruh, atau biaya perolehan yang dipeluruh menurut kurva kategori + faktor kondisi.
 *  C. Harga impas ekonomi       = harga jual kotor minimum agar target pemulihan tercapai setelah biaya jual.
 *
 * Rumus harga:
 *   target            = ditentukan kebijakan: nilai buku | biaya perolehan | biaya perolehan + biaya pemeliharaan
 *                       | estimasi nilai pasar | target kustom
 *   harga_minimum     = (target + biaya_jual_tetap) / (1 - fee%)             dibulatkan KE ATAS ke 2 desimal
 *   harga_pasang      = harga_minimum / (1 - margin_negosiasi%)              ruang tawar-menawar agar harga minimum tetap tercapai
 *   hasil_bersih(P)   = P * (1 - fee%) - biaya_jual_tetap
 *   laba/rugi_akuntansi(P) = hasil_bersih(P) - nilai_buku                    (bukan jaminan untung/rugi ekonomi)
 *
 * Sistem tidak pernah menyatakan nilai buku sama dengan nilai pasar, dan harga berbasis nilai buku tidak menjamin
 * pemilik tidak merugi secara ekonomi; hal itu dituangkan pada `notes`.
 */
final class SellingPriceAdvisor
{
    /**
     * @param  list<DepreciationPeriod>  $schedule  jadwal penyusutan aset (kosong bila tidak disusutkan)
     * @param  string  $sellingFeePercent  fee/komisi persentase dari harga jual (0..99)
     * @param  string  $fixedSellingCosts  biaya jual tetap (iklan, ongkos kirim, dll.)
     * @param  string  $negotiationMarginPercent  ruang negosiasi pada harga pasang (0..99)
     * @param  string  $maintenanceTotal  total biaya pemeliharaan historis (dipakai kebijakan ownership_cost)
     */
    public static function advise(
        string $acquisitionCost,
        string $acquisitionDate,
        array $schedule,
        string $asOf,
        string $annualMarketDecayPercent,
        string $conditionFactor,
        ?string $latestMarketAmount,
        ?string $latestMarketDate,
        PricingPolicy $policy = PricingPolicy::BookValue,
        ?string $customTarget = null,
        string $sellingFeePercent = '0',
        string $fixedSellingCosts = '0',
        string $negotiationMarginPercent = '0',
        string $maintenanceTotal = '0',
    ): SellingPriceAdvice {
        foreach (['fee' => $sellingFeePercent, 'margin' => $negotiationMarginPercent] as $name => $pct) {
            if (preg_match('/^\d{1,2}(\.\d{1,4})?$/', $pct) !== 1) {
                throw new DomainRuleViolation('Persentase '.($name === 'fee' ? 'biaya jual' : 'margin negosiasi').' harus antara 0 dan kurang dari 100.', $name === 'fee' ? 'selling_fee_percent' : 'negotiation_margin_percent');
            }
        }
        if ($policy === PricingPolicy::Custom && $customTarget === null) {
            throw new DomainRuleViolation('Target kustom wajib diisi untuk kebijakan kustom.', 'custom_target');
        }

        $cost = Decimal::normalize($acquisitionCost);
        $book = BookValueCalculator::at($cost, $schedule, $asOf);
        $market = MarketValueEstimator::estimate($cost, $acquisitionDate, $asOf, $annualMarketDecayPercent, $conditionFactor, $latestMarketAmount, $latestMarketDate);

        $target = match ($policy) {
            PricingPolicy::BookValue => $book['book_value'],
            PricingPolicy::AcquisitionCost => $cost,
            PricingPolicy::OwnershipCost => Decimal::add($cost, Decimal::normalize($maintenanceTotal)),
            PricingPolicy::MarketValue => $market['value'],
            PricingPolicy::Custom => Decimal::normalize((string) $customTarget),
        };

        $fixed = Decimal::normalize($fixedSellingCosts);
        $minimum = Money::ceil(bcdiv(Decimal::add($target, $fixed), bcsub('1', bcdiv($sellingFeePercent, '100', 10), 10), 10), 2);
        $listing = Money::ceil(bcdiv($minimum, bcsub('1', bcdiv($negotiationMarginPercent, '100', 10), 10), 10), 2);

        $notes = ['Nilai buku adalah angka akuntansi dari penyusutan, bukan harga pasar.'];
        if ($policy === PricingPolicy::BookValue) {
            $notes[] = 'Menjual di atas nilai buku tidak menjamin pemilik tidak rugi secara ekonomi; bandingkan juga dengan biaya perolehan.';
        }
        if (Decimal::cmp($minimum, $market['value']) > 0) {
            $notes[] = 'Harga minimum lebih tinggi dari estimasi nilai pasar; aset mungkin sulit terjual pada harga tersebut.';
        }
        if ($market['basis'] === MarketValueEstimator::BASIS_COST_CURVE) {
            $notes[] = 'Estimasi nilai pasar dihitung dari kurva peluruhan kategori karena belum ada valuasi pasar; masukkan valuasi pasar untuk hasil lebih akurat.';
        }

        return new SellingPriceAdvice(
            policy: $policy,
            acquisitionCost: $cost,
            accumulatedDepreciation: $book['accumulated'],
            bookValue: $book['book_value'],
            estimatedMarketValue: $market['value'],
            marketBasis: $market['basis'],
            marketReferenceDate: $market['reference_date'],
            targetRecoveryValue: $target,
            recommendedMinimumPrice: $minimum,
            suggestedListingPrice: $listing,
            sellingFeePercent: Decimal::normalize($sellingFeePercent),
            fixedSellingCosts: $fixed,
            expectedGainLossAtMinimum: self::gainLoss($minimum, $sellingFeePercent, $fixed, $book['book_value']),
            notes: $notes,
        );
    }

    /** Hasil bersih penjualan pada harga $price setelah fee dan biaya tetap. */
    public static function netProceeds(string $price, string $sellingFeePercent, string $fixedSellingCosts): string
    {
        $fee = Decimal::mul(Decimal::normalize($price), Decimal::div($sellingFeePercent, '100', 10));

        return Decimal::sub(Decimal::sub(Decimal::normalize($price), $fee), Decimal::normalize($fixedSellingCosts));
    }

    /** Laba (+) / rugi (-) akuntansi bila terjual pada harga $price. */
    public static function gainLoss(string $price, string $sellingFeePercent, string $fixedSellingCosts, string $bookValue): string
    {
        return Decimal::sub(self::netProceeds($price, $sellingFeePercent, $fixedSellingCosts), $bookValue);
    }
}
