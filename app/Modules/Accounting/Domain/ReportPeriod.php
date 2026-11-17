<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

/** Rentang laporan: harian, mingguan (Senin–Minggu), bulanan, tahunan, atau kustom (PRD §6.6). */
final readonly class ReportPeriod
{
    public const VIEWS = ['daily', 'weekly', 'monthly', 'yearly', 'custom'];

    private function __construct(
        public string $view,
        public string $from,
        public string $to,
        public string $label,
    ) {}

    public static function resolve(string $view, ?string $anchor = null, ?string $from = null, ?string $to = null, ?string $today = null): self
    {
        $today ??= date('Y-m-d');
        $anchorDate = self::date($anchor ?: $today);

        switch ($view) {
            case 'daily':
                $d = $anchorDate->format('Y-m-d');

                return new self($view, $d, $d, $anchorDate->format('d/m/Y'));
            case 'weekly':
                $dow = (int) $anchorDate->format('N');
                $start = $anchorDate->modify('-'.($dow - 1).' days');
                $end = $start->modify('+6 days');

                return new self($view, $start->format('Y-m-d'), $end->format('Y-m-d'), $start->format('d/m/Y').' – '.$end->format('d/m/Y'));
            case 'yearly':
                $y = $anchorDate->format('Y');

                return new self($view, "{$y}-01-01", "{$y}-12-31", $y);
            case 'custom':
                $start = self::date($from ?: $anchorDate->format('Y-m-01'));
                $end = self::date($to ?: $today);
                if ($end < $start) {
                    throw new InvalidArgumentException('Tanggal akhir tidak boleh sebelum tanggal awal.');
                }

                return new self($view, $start->format('Y-m-d'), $end->format('Y-m-d'), $start->format('d/m/Y').' – '.$end->format('d/m/Y'));
            case 'monthly':
            default:
                $start = $anchorDate->modify('first day of this month');
                $end = $anchorDate->modify('last day of this month');

                return new self('monthly', $start->format('Y-m-d'), $end->format('Y-m-d'), $start->format('m/Y'));
        }
    }

    /** Rentang dengan panjang sama tepat sebelum rentang ini (untuk perbandingan). */
    public function previous(): self
    {
        $start = self::date($this->from);
        $end = self::date($this->to);

        return match ($this->view) {
            'monthly' => self::resolve('monthly', $start->modify('-1 month')->format('Y-m-d')),
            'yearly' => self::resolve('yearly', $start->modify('-1 year')->format('Y-m-d')),
            default => (function () use ($start, $end) {
                $days = (int) $start->diff($end)->days + 1;

                return new self('custom', $start->modify("-{$days} days")->format('Y-m-d'), $start->modify('-1 day')->format('Y-m-d'), 'sebelumnya');
            })(),
        };
    }

    private static function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("Tanggal tidak valid: {$value}");
        }

        return $date;
    }
}
