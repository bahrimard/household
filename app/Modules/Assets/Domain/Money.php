<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;

/** Parsing masukan angka dari pengguna menjadi string desimal (tanpa float untuk perhitungan). */
final class Money
{
    /** Jumlah uang tidak negatif, maksimal 16 digit bulat dan 4 desimal. */
    public static function parse(mixed $value, string $field = 'amount'): string
    {
        if (is_array($value) || is_object($value) || is_bool($value)) {
            throw new DomainRuleViolation('Jumlah harus berupa angka desimal.', $field);
        }
        if (is_float($value)) {
            // Hanya di batas input (angka JSON): langsung diformat ke teks, tidak dipakai berhitung.
            $value = abs($value) < 1.0e15 ? number_format($value, 4, '.', '') : '';
        }
        $text = is_int($value) ? (string) $value : trim((string) $value);

        if (preg_match('/^\d{1,16}(\.\d{1,4})?$/', $text) !== 1) {
            throw new DomainRuleViolation('Jumlah harus angka desimal tidak negatif (maksimal 16 digit dan 4 angka desimal).', $field);
        }

        return Decimal::normalize($text);
    }

    public static function parsePositive(mixed $value, string $field = 'amount'): string
    {
        $amount = self::parse($value, $field);
        if (Decimal::cmp($amount, '0') <= 0) {
            throw new DomainRuleViolation('Jumlah harus lebih besar dari nol.', $field);
        }

        return $amount;
    }

    /** Persentase 0..100 dengan maksimal 4 desimal. */
    public static function percent(mixed $value, string $field = 'percent'): string
    {
        if (is_array($value) || is_object($value) || is_bool($value)) {
            throw new DomainRuleViolation('Persentase harus berupa angka.', $field);
        }
        $text = is_int($value) ? (string) $value : trim((string) (is_float($value) ? number_format($value, 4, '.', '') : $value));
        if (preg_match('/^\d{1,3}(\.\d{1,4})?$/', $text) !== 1 || Decimal::cmp($text, '100') > 0) {
            throw new DomainRuleViolation('Persentase harus angka antara 0 dan 100.', $field);
        }

        return Decimal::normalize($text);
    }

    /** Pembulatan ke atas pada $scale desimal (dipakai harga minimum agar tidak pernah kurang dari target). */
    public static function ceil(string $value, int $scale = 2): string
    {
        $truncated = bcadd($value, '0', $scale);
        if (bccomp($truncated, $value, 10) < 0) {
            $truncated = bcadd($truncated, '0.'.str_repeat('0', $scale - 1).'1', $scale);
        }

        return Decimal::normalize($truncated);
    }
}
