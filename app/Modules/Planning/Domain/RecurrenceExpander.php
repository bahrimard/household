<?php

declare(strict_types=1);

namespace App\Modules\Planning\Domain;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Meng-expand kemunculan acara berulang dalam rentang [from, to).
 *
 * - Perhitungan memakai waktu dinding (wall clock) pada zona waktu acara, sehingga jam lokal tetap sama
 *   melewati pergantian DST (instan UTC-nya yang bergeser).
 * - Bulanan/tahunan pada tanggal yang tidak ada di bulan itu (31 Februari, 29 Februari tahun biasa) dimajukan
 *   ke hari terakhir bulan tersebut, sehingga tiap periode tepat menghasilkan satu kemunculan (keputusan produk;
 *   RFC 5545 melewatkannya).
 * - COUNT menghitung semua kemunculan sejak awal, termasuk yang dikecualikan (sesuai RFC 5545).
 * - UNTIL inklusif. Bila berupa tanggal, berlaku sampai akhir hari lokal tersebut.
 */
final class RecurrenceExpander
{
    private const MAX_PERIODS = 20000;

    /**
     * @param  list<string>  $exceptionDates  tanggal lokal (Y-m-d) kemunculan yang dikecualikan
     * @return list<Occurrence>
     */
    public function expand(
        ?RecurrenceRule $rule,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $timezone,
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $exceptionDates = [],
        bool $allDay = false,
        int $limit = 2000,
    ): array {
        $tz = new DateTimeZone($timezone);
        $startLocal = $start->setTimezone($tz);
        $endLocal = $end->setTimezone($tz);
        $seconds = max(0, $end->getTimestamp() - $start->getTimestamp());
        $dayDuration = $allDay ? $this->daysBetween($startLocal->format('Y-m-d'), $endLocal->format('Y-m-d')) : 0;

        if ($rule === null) {
            $date = $startLocal->format('Y-m-d');

            return $this->overlaps($start, $end, $from, $to) && ! in_array($date, $exceptionDates, true)
                ? [new Occurrence($start->utc(), $end->utc(), $date)]
                : [];
        }

        [$h, $i, $s] = [(int) $startLocal->format('G'), (int) $startLocal->format('i'), (int) $startLocal->format('s')];
        $base = [(int) $startLocal->format('Y'), (int) $startLocal->format('n'), (int) $startLocal->format('j')];
        $until = $this->untilInstant($rule, $tz);
        $exceptions = array_flip($exceptionDates);
        $startPeriod = $rule->count === null ? $this->skipAhead($rule, $base, $from, $tz, (int) ceil($seconds / 86400) + $dayDuration + 1) : 0;

        $out = [];
        $n = 0;
        for ($p = $startPeriod; $p < $startPeriod + self::MAX_PERIODS; $p++) {
            foreach ($this->periodDates($rule, $base, $p) as [$y, $m, $d]) {
                if ([$y, $m, $d] < $base) {
                    continue; // sebelum DTSTART (mis. hari awal pada minggu pertama)
                }
                $n++;
                if ($rule->count !== null && $n > $rule->count) {
                    return $out;
                }

                $occStart = CarbonImmutable::create($y, $m, $d, $h, $i, $s, $tz);
                if ($until !== null && $occStart->greaterThan($until)) {
                    return $out;
                }
                if ($occStart->greaterThanOrEqualTo($to)) {
                    return $out;
                }

                if ($allDay) {
                    $occEnd = $this->wall($this->addDays([$y, $m, $d], $dayDuration), $h, $i, $s, $tz);
                } else {
                    $occEnd = CarbonImmutable::createFromTimestampUTC($occStart->getTimestamp() + $seconds);
                }

                $key = sprintf('%04d-%02d-%02d', $y, $m, $d);
                if (isset($exceptions[$key])) {
                    continue;
                }
                if (! $this->overlaps($occStart, $occEnd, $from, $to)) {
                    continue;
                }

                $out[] = new Occurrence($occStart->utc(), $occEnd->utc(), $key);
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }

        return $out;
    }

    /** Kemunculan pertama yang dimulai pada atau setelah $after (batas pencarian 2 tahun), atau null. */
    public function next(?RecurrenceRule $rule, CarbonImmutable $start, CarbonImmutable $end, string $timezone, CarbonImmutable $after, array $exceptionDates = [], bool $allDay = false): ?Occurrence
    {
        foreach ($this->expand($rule, $start, $end, $timezone, $after, $after->addYears(2), $exceptionDates, $allDay, 50) as $o) {
            if ($o->startsAt->greaterThanOrEqualTo($after)) {
                return $o;
            }
        }

        return null;
    }

    private function overlaps(CarbonImmutable $s, CarbonImmutable $e, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        if ($s->greaterThanOrEqualTo($to)) {
            return false;
        }

        return $s->greaterThanOrEqualTo($from) || $e->greaterThan($from);
    }

    private function untilInstant(RecurrenceRule $rule, DateTimeZone $tz): ?CarbonImmutable
    {
        if ($rule->untilAt !== null) {
            return $rule->untilAt;
        }
        if ($rule->untilDate !== null) {
            [$y, $m, $d] = array_map('intval', explode('-', $rule->untilDate));

            return CarbonImmutable::create($y, $m, $d, 23, 59, 59, $tz);
        }

        return null;
    }

    /**
     * @param  array{int, int, int}  $base
     * @return list<array{int, int, int}>
     */
    private function periodDates(RecurrenceRule $rule, array $base, int $p): array
    {
        $step = $p * $rule->interval;

        switch ($rule->freq) {
            case 'DAILY':
                return [$this->addDays($base, $step)];

            case 'WEEKLY':
                $monday = $this->addDays($base, -$this->weekdayIndex($base) + $step * 7);
                $offsets = $rule->byDay === [] ? [$this->weekdayIndex($base)] : array_map(fn (string $t) => array_search(substr($t, -2), RecurrenceRule::WEEKDAYS, true), $rule->byDay);
                $offsets = array_values(array_unique($offsets));
                sort($offsets);

                return array_map(fn (int $o) => $this->addDays($monday, $o), $offsets);

            case 'MONTHLY':
                $ym = $base[0] * 12 + ($base[1] - 1) + $step;
                $y = intdiv($ym, 12);
                $m = $ym % 12 + 1;
                if ($rule->byDay !== []) {
                    return array_map(fn (int $d) => [$y, $m, $d], $this->monthDaysByDay($y, $m, $rule->byDay));
                }

                return [[$y, $m, min($base[2], $this->daysInMonth($y, $m))]];

            default: // YEARLY
                $y = $base[0] + $step;

                return [[$y, $base[1], min($base[2], $this->daysInMonth($y, $base[1]))]];
        }
    }

    /**
     * @param  list<string>  $byDay
     * @return list<int>
     */
    private function monthDaysByDay(int $y, int $m, array $byDay): array
    {
        $dim = $this->daysInMonth($y, $m);
        $firstIdx = $this->weekdayIndex([$y, $m, 1]);
        $days = [];

        foreach ($byDay as $token) {
            preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', $token, $match);
            $idx = (int) array_search($match[2], RecurrenceRule::WEEKDAYS, true);
            $all = [];
            for ($d = 1 + (($idx - $firstIdx + 7) % 7); $d <= $dim; $d += 7) {
                $all[] = $d;
            }
            if ($match[1] === '') {
                array_push($days, ...$all);

                continue;
            }
            $ord = (int) $match[1];
            $pick = $ord > 0 ? ($all[$ord - 1] ?? null) : ($all[count($all) + $ord] ?? null);
            if ($pick !== null) {
                $days[] = $pick;
            }
        }

        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    /**
     * Lompat ke periode mendekati $from agar rentang jauh dari DTSTART tidak mengiterasi dari awal (hanya tanpa COUNT).
     *
     * @param  array{int, int, int}  $base
     */
    private function skipAhead(RecurrenceRule $rule, array $base, CarbonImmutable $from, DateTimeZone $tz, int $lookbackDays): int
    {
        $f = $from->setTimezone($tz)->subDays($lookbackDays);
        $target = [(int) $f->format('Y'), (int) $f->format('n'), (int) $f->format('j')];
        if ($target <= $base) {
            return 0;
        }

        $periods = match ($rule->freq) {
            'DAILY' => $this->daysBetween($this->iso($base), $this->iso($target)),
            'WEEKLY' => intdiv($this->daysBetween($this->iso($this->addDays($base, -$this->weekdayIndex($base))), $this->iso($this->addDays($target, -$this->weekdayIndex($target)))), 7),
            'MONTHLY' => ($target[0] * 12 + $target[1]) - ($base[0] * 12 + $base[1]),
            default => $target[0] - $base[0],
        };

        return max(0, intdiv($periods, $rule->interval) - 1);
    }

    /** @param  array{int, int, int}  $date */
    private function addDays(array $date, int $days): array
    {
        $d = (new DateTimeImmutable(sprintf('%04d-%02d-%02d', ...$date), new DateTimeZone('UTC')))->modify(sprintf('%+d days', $days));

        return [(int) $d->format('Y'), (int) $d->format('n'), (int) $d->format('j')];
    }

    /** @param  array{int, int, int}  $date */
    private function weekdayIndex(array $date): int
    {
        return (int) (new DateTimeImmutable(sprintf('%04d-%02d-%02d', ...$date), new DateTimeZone('UTC')))->format('N') - 1;
    }

    private function daysInMonth(int $y, int $m): int
    {
        return (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), new DateTimeZone('UTC')))->format('t');
    }

    private function daysBetween(string $a, string $b): int
    {
        $utc = new DateTimeZone('UTC');

        return (int) (new DateTimeImmutable($a, $utc))->diff(new DateTimeImmutable($b, $utc))->format('%r%a');
    }

    /** @param  array{int, int, int}  $date */
    private function iso(array $date): string
    {
        return sprintf('%04d-%02d-%02d', ...$date);
    }

    /** @param  array{int, int, int}  $date */
    private function wall(array $date, int $h, int $i, int $s, DateTimeZone $tz): CarbonImmutable
    {
        return CarbonImmutable::create($date[0], $date[1], $date[2], $h, $i, $s, $tz);
    }
}
