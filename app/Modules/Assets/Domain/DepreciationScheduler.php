<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use DateTimeImmutable;

/**
 * Pembentuk jadwal penyusutan bulanan (PRD §7.2). Murni: tidak menyentuh database.
 *
 * Konvensi:
 *  - Umur manfaat dalam bulan (N). Jadwal terdiri dari tepat N periode bulanan; periode 1 adalah bulan kalender yang
 *    memuat tanggal mulai penyusutan (bulan pertama dibebani penuh), periode N berakhir (N-1) bulan kemudian.
 *  - Jumlah yang disusutkan D = biaya - residu. Setiap periode dibulatkan ke 4 desimal; sisa pembulatan SELALU
 *    dibebankan pada periode terakhir sehingga total tepat D dan nilai buku akhir tepat = residu (tidak pernah di bawahnya).
 *
 * Metode:
 *  - Garis lurus:  jumlah_k = D / N                                  (k = 1..N-1)
 *  - Saldo menurun: tarif bulanan r = faktor / N (faktor bawaan 1,5);  jumlah_k = NB_{k-1} * r
 *  - Saldo menurun ganda: seperti di atas dengan faktor 2.
 *    Pada saldo menurun, bila garis lurus atas sisa umur ((NB_{k-1} - residu) / (N - k + 1)) lebih besar dari jumlah
 *    saldo menurun, dipakai nilai yang lebih besar (peralihan ke garis lurus) agar residu tercapai tepat pada bulan N
 *    tanpa lonjakan di bulan terakhir. Jumlah tidak pernah melebihi (NB_{k-1} - residu).
 */
final class DepreciationScheduler
{
    /**
     * @return list<DepreciationPeriod> kosong bila tidak ada yang disusutkan (biaya = residu)
     *
     * @throws DomainRuleViolation
     */
    public static function generate(
        string $cost,
        string $salvage,
        int $lifeMonths,
        string $startDate,
        DepreciationMethod $method = DepreciationMethod::StraightLine,
        ?string $decliningFactor = null,
    ): array {
        $cost = Decimal::normalize($cost);
        $salvage = Decimal::normalize($salvage);
        if (Decimal::cmp($cost, '0') < 0 || Decimal::cmp($salvage, '0') < 0) {
            throw new DomainRuleViolation('Biaya dan nilai residu tidak boleh negatif.', 'acquisition_cost');
        }
        if (Decimal::cmp($salvage, $cost) > 0) {
            throw new DomainRuleViolation('Nilai residu tidak boleh melebihi biaya perolehan.', 'salvage_value');
        }
        if ($lifeMonths < 1 || $lifeMonths > 1200) {
            throw new DomainRuleViolation('Umur manfaat harus antara 1 dan 1200 bulan.', 'useful_life_months');
        }
        $start = self::date($startDate);
        $depreciable = Decimal::sub($cost, $salvage);
        if (Decimal::isZero($depreciable)) {
            return [];
        }

        $factor = $decliningFactor ?? $method->defaultFactor();
        if ($method === DepreciationMethod::DoubleDeclining) {
            $factor = '2';
        }
        if ($method !== DepreciationMethod::StraightLine && ($factor === null || preg_match('/^\d{1,2}(\.\d{1,3})?$/', $factor) !== 1 || bccomp($factor, '0', 3) <= 0 || bccomp($factor, '5', 3) > 0)) {
            throw new DomainRuleViolation('Faktor saldo menurun harus lebih dari 0 dan paling banyak 5.', 'declining_factor');
        }

        $monthlyRate = $method === DepreciationMethod::StraightLine ? null : bcdiv((string) $factor, (string) $lifeMonths, 12);
        $straight = Decimal::div($depreciable, (string) $lifeMonths);

        $periods = [];
        $accumulated = '0.0000';
        $bookValue = $cost;
        for ($k = 1; $k <= $lifeMonths; $k++) {
            $remaining = Decimal::sub($bookValue, $salvage);
            if ($k === $lifeMonths) {
                $amount = $remaining;                                   // sisa pembulatan jatuh di bulan terakhir
            } elseif ($monthlyRate === null) {
                $amount = Decimal::min($straight, $remaining);
            } else {
                $declining = Decimal::mul($bookValue, $monthlyRate);
                $switch = Decimal::div($remaining, (string) ($lifeMonths - $k + 1));
                $amount = Decimal::min(Decimal::max($declining, $switch), $remaining);
            }

            $accumulated = Decimal::add($accumulated, $amount);
            $bookValue = Decimal::sub($cost, $accumulated);
            $monthStart = $start->modify('first day of this month')->modify('+'.($k - 1).' months');
            $periods[] = new DepreciationPeriod(
                $k,
                $k === 1 ? $start->format('Y-m-d') : $monthStart->format('Y-m-d'),
                $monthStart->modify('last day of this month')->format('Y-m-d'),
                $amount,
                $accumulated,
                $bookValue,
            );
        }

        return $periods;
    }

    private static function date(string $value): DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($d === false || $d->format('Y-m-d') !== $value) {
            throw new DomainRuleViolation('Tanggal mulai penyusutan harus berformat Y-m-d.', 'depreciation_start');
        }

        return $d;
    }
}
