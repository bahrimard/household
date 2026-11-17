<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

use App\Shared\Domain\Decimal;
use DateTimeImmutable;

/**
 * Estimasi nilai pasar (PRD §7.3 butir B). Ini PERKIRAAN, bukan fakta, dan tidak pernah disamakan dengan nilai buku.
 *
 * Rumus (peluruhan nominal tahunan d, majemuk bulanan):
 *   f(m)  = (1 - d/12)^m                               m = jumlah bulan penuh sejak titik acuan
 *   Bila ada valuasi pasar/taksiran terakhir (jumlah V pada tanggal t):  nilai = V * f(bulan sejak t)
 *   Bila tidak ada:  nilai = biaya_perolehan * f(bulan sejak perolehan) * faktor_kondisi
 * Faktor kondisi hanya dipakai pada kurva dari biaya karena valuasi pengguna sudah mencerminkan kondisi.
 * Nilai tidak pernah negatif. d = 0 (mis. tanah) berarti tidak ada peluruhan; tidak ada asumsi kenaikan harga.
 */
final class MarketValueEstimator
{
    public const BASIS_VALUATION = 'valuation';

    public const BASIS_COST_CURVE = 'cost_curve';

    /**
     * @return array{value: string, basis: string, reference_date: string, months: int}
     */
    public static function estimate(
        string $acquisitionCost,
        string $acquisitionDate,
        string $asOf,
        string $annualDecayPercent,
        string $conditionFactor = '1',
        ?string $latestValuationAmount = null,
        ?string $latestValuationDate = null,
    ): array {
        $useValuation = $latestValuationAmount !== null && $latestValuationDate !== null && $latestValuationDate <= $asOf;
        $base = $useValuation ? Decimal::normalize($latestValuationAmount) : Decimal::normalize($acquisitionCost);
        $from = $useValuation ? $latestValuationDate : $acquisitionDate;
        $months = self::monthsBetween((string) $from, $asOf);

        $value = Decimal::mul($base, self::factor($annualDecayPercent, $months));
        if (! $useValuation) {
            $value = Decimal::mul($value, $conditionFactor);
        }
        if (Decimal::cmp($value, '0') < 0) {
            $value = '0.0000';
        }

        return [
            'value' => $value,
            'basis' => $useValuation ? self::BASIS_VALUATION : self::BASIS_COST_CURVE,
            'reference_date' => (string) $from,
            'months' => $months,
        ];
    }

    /** (1 - d/12)^m dengan presisi 12 desimal. */
    public static function factor(string $annualDecayPercent, int $months): string
    {
        $monthly = bcsub('1', bcdiv(bcdiv($annualDecayPercent, '100', 12), '12', 12), 12);
        if (bccomp($monthly, '0', 12) < 0) {
            return '0';
        }
        $result = '1';
        for ($i = 0; $i < $months; $i++) {
            $result = bcmul($result, $monthly, 12);
        }

        return $result;
    }

    /** Bulan penuh dari $from ke $to (0 bila $to sebelum $from). */
    public static function monthsBetween(string $from, string $to): int
    {
        $a = new DateTimeImmutable($from);
        $b = new DateTimeImmutable($to);
        if ($b <= $a) {
            return 0;
        }
        $diff = $a->diff($b);

        return $diff->y * 12 + $diff->m;
    }
}
