<?php

declare(strict_types=1);

namespace App\Modules\Planning\Domain;

use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;

/**
 * Aturan pengulangan: subset RRULE (RFC 5545) yang didukung aplikasi.
 * FREQ=DAILY|WEEKLY|MONTHLY|YEARLY; INTERVAL; COUNT atau UNTIL; BYDAY (WEEKLY: MO,WE; MONTHLY: boleh ordinal 2TU, -1FR).
 */
final readonly class RecurrenceRule
{
    public const FREQS = ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

    /** Urutan hari dalam seminggu, Senin = 0 (WKST=MO). */
    public const WEEKDAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    /**
     * @param  list<string>  $byDay  mis. ['MO','WE'] atau ['2TU']
     * @param  string|null  $untilDate  tanggal lokal (Y-m-d), inklusif sampai akhir hari tersebut
     * @param  CarbonImmutable|null  $untilAt  batas berupa instan (UTC)
     */
    public function __construct(
        public string $freq,
        public int $interval = 1,
        public ?int $count = null,
        public ?string $untilDate = null,
        public ?CarbonImmutable $untilAt = null,
        public array $byDay = [],
    ) {
        if (! in_array($freq, self::FREQS, true)) {
            throw new DomainRuleViolation('Frekuensi pengulangan tidak didukung.', 'recurrence');
        }
        if ($interval < 1 || $interval > 999) {
            throw new DomainRuleViolation('Interval pengulangan harus antara 1 dan 999.', 'recurrence');
        }
        if ($count !== null && ($count < 1 || $count > 5000)) {
            throw new DomainRuleViolation('Jumlah pengulangan harus antara 1 dan 5000.', 'recurrence');
        }
        if ($count !== null && ($untilDate !== null || $untilAt !== null)) {
            throw new DomainRuleViolation('COUNT dan UNTIL tidak boleh dipakai bersamaan.', 'recurrence');
        }
        if ($untilDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $untilDate) !== 1) {
            throw new DomainRuleViolation('Tanggal berakhir pengulangan tidak valid.', 'recurrence');
        }
        $this->assertByDay($freq, $byDay);
    }

    /** @param  list<string>  $byDay */
    private function assertByDay(string $freq, array $byDay): void
    {
        if ($byDay === []) {
            return;
        }
        if (! in_array($freq, ['WEEKLY', 'MONTHLY'], true)) {
            throw new DomainRuleViolation('BYDAY hanya didukung untuk pengulangan mingguan dan bulanan.', 'recurrence');
        }
        foreach ($byDay as $token) {
            if (preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', $token, $m) !== 1) {
                throw new DomainRuleViolation("BYDAY tidak valid: {$token}.", 'recurrence');
            }
            if ($m[1] !== '' && $freq === 'WEEKLY') {
                throw new DomainRuleViolation('BYDAY mingguan tidak boleh memakai urutan (mis. 2TU).', 'recurrence');
            }
            if ($m[1] !== '' && (abs((int) $m[1]) < 1 || abs((int) $m[1]) > 5)) {
                throw new DomainRuleViolation("Urutan BYDAY tidak valid: {$token}.", 'recurrence');
            }
        }
    }

    public static function parse(string $rule): self
    {
        $rule = trim($rule);
        if (str_starts_with(strtoupper($rule), 'RRULE:')) {
            $rule = substr($rule, 6);
        }

        $parts = [];
        foreach (explode(';', $rule) as $segment) {
            if ($segment === '') {
                continue;
            }
            $pair = explode('=', $segment, 2);
            if (count($pair) !== 2 || $pair[1] === '') {
                throw new DomainRuleViolation('Aturan pengulangan tidak valid.', 'recurrence');
            }
            $parts[strtoupper($pair[0])] = $pair[1];
        }

        $unsupported = array_diff(array_keys($parts), ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'BYDAY', 'WKST']);
        if ($unsupported !== []) {
            throw new DomainRuleViolation('Bagian aturan pengulangan tidak didukung: '.implode(', ', $unsupported).'.', 'recurrence');
        }
        if (! isset($parts['FREQ'])) {
            throw new DomainRuleViolation('Aturan pengulangan harus memiliki FREQ.', 'recurrence');
        }

        foreach (['INTERVAL', 'COUNT'] as $numeric) {
            if (isset($parts[$numeric]) && preg_match('/^\d{1,5}$/', $parts[$numeric]) !== 1) {
                throw new DomainRuleViolation("{$numeric} harus berupa bilangan bulat positif.", 'recurrence');
            }
        }

        $untilDate = null;
        $untilAt = null;
        if (isset($parts['UNTIL'])) {
            $u = $parts['UNTIL'];
            if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $u, $m) === 1) {
                $untilDate = "{$m[1]}-{$m[2]}-{$m[3]}";
                if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    throw new DomainRuleViolation('UNTIL bukan tanggal yang valid.', 'recurrence');
                }
            } elseif (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z$/', $u, $m) === 1) {
                $untilAt = CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6], 'UTC');
            } else {
                throw new DomainRuleViolation('UNTIL tidak valid.', 'recurrence');
            }
        }

        $byDay = isset($parts['BYDAY']) ? array_map('strtoupper', explode(',', $parts['BYDAY'])) : [];

        return new self(
            strtoupper($parts['FREQ']),
            isset($parts['INTERVAL']) ? (int) $parts['INTERVAL'] : 1,
            isset($parts['COUNT']) ? (int) $parts['COUNT'] : null,
            $untilDate,
            $untilAt,
            $byDay,
        );
    }

    /** @param  list<string>  $byDay */
    public static function make(string $freq, int $interval = 1, ?int $count = null, ?string $untilDate = null, array $byDay = []): self
    {
        return new self(strtoupper($freq), $interval, $count, $untilDate, null, $byDay);
    }

    public function toString(): string
    {
        $out = ['FREQ='.$this->freq];
        if ($this->interval > 1) {
            $out[] = 'INTERVAL='.$this->interval;
        }
        if ($this->byDay !== []) {
            $out[] = 'BYDAY='.implode(',', $this->byDay);
        }
        if ($this->count !== null) {
            $out[] = 'COUNT='.$this->count;
        }
        if ($this->untilDate !== null) {
            $out[] = 'UNTIL='.str_replace('-', '', $this->untilDate);
        }
        if ($this->untilAt !== null) {
            $out[] = 'UNTIL='.$this->untilAt->utc()->format('Ymd\THis\Z');
        }

        return implode(';', $out);
    }

    private const DAY_NAMES = ['MO' => 'Senin', 'TU' => 'Selasa', 'WE' => 'Rabu', 'TH' => 'Kamis', 'FR' => 'Jumat', 'SA' => 'Sabtu', 'SU' => 'Minggu'];

    private const MONTH_NAMES = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    /** Kalimat bahasa Indonesia untuk pengguna, mis. "Setiap minggu pada Senin dan Rabu, 3 kali". */
    public function describe(): string
    {
        $unit = ['DAILY' => 'hari', 'WEEKLY' => 'minggu', 'MONTHLY' => 'bulan', 'YEARLY' => 'tahun'][$this->freq];
        $text = $this->interval === 1 ? "Setiap {$unit}" : "Setiap {$this->interval} {$unit}";

        if ($this->byDay !== []) {
            $text .= ' pada '.$this->joinList(array_map($this->describeDay(...), $this->byDay));
        }
        if ($this->count !== null) {
            $text .= ", {$this->count} kali";
        }
        $until = $this->untilDate ?? $this->untilAt?->utc()->format('Y-m-d');
        if ($until !== null) {
            [$y, $m, $d] = array_map('intval', explode('-', $until));
            $text .= ', sampai '.$d.' '.self::MONTH_NAMES[$m].' '.$y;
        }

        return $text;
    }

    private function describeDay(string $token): string
    {
        preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', $token, $m);
        $day = self::DAY_NAMES[$m[2]];
        if ($m[1] === '') {
            return $day;
        }
        $nth = (int) $m[1];

        return match (true) {
            $nth === -1 => "{$day} terakhir",
            $nth < 0 => $day.' ke-'.abs($nth).' dari akhir',
            default => "{$day} ke-{$nth}",
        };
    }

    /** @param  list<string>  $items */
    private function joinList(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);

        return implode(', ', $items).' dan '.$last;
    }

    public function isFinite(): bool
    {
        return $this->count !== null || $this->untilDate !== null || $this->untilAt !== null;
    }
}
