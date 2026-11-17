<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

use App\Shared\Domain\Decimal;

/**
 * Nilai buku = biaya perolehan - akumulasi penyusutan (PRD §7.2).
 * Akumulasi pada tanggal T = jumlah penyusutan periode yang BERAKHIR pada atau sebelum T (bulan berjalan belum
 * disusutkan sampai akhir bulan; tidak ada pro-rata harian).
 */
final class BookValueCalculator
{
    /** @param  list<DepreciationPeriod>  $schedule */
    public static function accumulatedAt(array $schedule, string $asOf): string
    {
        $accumulated = '0.0000';
        foreach ($schedule as $period) {
            if ($period->periodEnd <= $asOf) {
                $accumulated = Decimal::add($accumulated, $period->amount);
            }
        }

        return $accumulated;
    }

    /**
     * @param  list<DepreciationPeriod>  $schedule
     * @return array{accumulated: string, book_value: string}
     */
    public static function at(string $cost, array $schedule, string $asOf): array
    {
        $accumulated = self::accumulatedAt($schedule, $asOf);

        return ['accumulated' => $accumulated, 'book_value' => Decimal::sub(Decimal::normalize($cost), $accumulated)];
    }
}
