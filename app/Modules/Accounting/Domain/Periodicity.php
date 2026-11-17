<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

/** Perhitungan tanggal kemunculan transaksi berulang. Bulanan/tahunan menjaga tanggal jangkar (31 Jan → 28/29 Feb → 31 Mar). */
final class Periodicity
{
    public const FREQUENCIES = ['daily', 'weekly', 'monthly', 'yearly'];

    /** Tanggal kemunculan ke-$index (0 = tanggal mulai). */
    public static function occurrence(string $start, string $frequency, int $interval, int $index): string
    {
        if ($interval < 1 || $index < 0) {
            throw new InvalidArgumentException('Interval harus >= 1 dan indeks >= 0.');
        }
        $date = new DateTimeImmutable($start);
        $steps = $index * $interval;

        return match ($frequency) {
            'daily' => $date->modify("+{$steps} days")->format('Y-m-d'),
            'weekly' => $date->modify('+'.($steps * 7).' days')->format('Y-m-d'),
            'monthly' => self::addMonths($date, $steps)->format('Y-m-d'),
            'yearly' => self::addMonths($date, $steps * 12)->format('Y-m-d'),
            default => throw new InvalidArgumentException("Frekuensi tidak dikenal: {$frequency}"),
        };
    }

    /** Kemunculan pertama pada atau setelah $from (null bila melewati $end). */
    public static function firstOnOrAfter(string $start, string $frequency, int $interval, string $from, ?string $end = null): ?string
    {
        $index = 0;
        while (true) {
            $date = self::occurrence($start, $frequency, $interval, $index);
            if ($end !== null && $date > $end) {
                return null;
            }
            if ($date >= $from) {
                return $date;
            }
            $index++;
            if ($index > 100000) {
                return null;
            }
        }
    }

    private static function addMonths(DateTimeImmutable $date, int $months): DateTimeImmutable
    {
        $day = (int) $date->format('j');
        $first = $date->modify('first day of this month')->modify("+{$months} months");
        $lastDay = (int) $first->format('t');

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min($day, $lastDay));
    }
}
