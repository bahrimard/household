<?php

declare(strict_types=1);

namespace App\Shared\Domain;

use InvalidArgumentException;

/**
 * Aritmetika desimal presisi tetap berbasis bcmath.
 * Semua angka berupa string numerik; float sengaja ditolak (PRD §15.4 poin 12).
 */
final class Decimal
{
    public const SCALE = 4;

    public static function normalize(string|int $value, int $scale = self::SCALE): string
    {
        $value = is_int($value) ? (string) $value : trim($value);

        if (! preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            throw new InvalidArgumentException("Bukan angka desimal yang valid: '{$value}'");
        }

        return self::round($value, $scale);
    }

    /** Pembulatan half-up (menjauhi nol) ke $scale digit. */
    public static function round(string $value, int $scale = self::SCALE): string
    {
        $negative = str_starts_with($value, '-');
        $half = '0.'.str_repeat('0', $scale).'5';
        $rounded = bcadd($value, ($negative ? '-' : '').$half, $scale + 1);
        $result = bcadd($rounded, '0', $scale);

        return self::stripNegativeZero($result);
    }

    public static function add(string $a, string $b, int $scale = self::SCALE): string
    {
        return self::stripNegativeZero(bcadd($a, $b, $scale));
    }

    public static function sub(string $a, string $b, int $scale = self::SCALE): string
    {
        return self::stripNegativeZero(bcsub($a, $b, $scale));
    }

    public static function mul(string $a, string $b, int $scale = self::SCALE): string
    {
        // Hitung dengan presisi lebih tinggi lalu bulatkan agar tidak ada bias pemotongan.
        return self::round(bcmul($a, $b, $scale + 6), $scale);
    }

    public static function div(string $a, string $b, int $scale = self::SCALE): string
    {
        if (bccomp($b, '0', 10) === 0) {
            throw new InvalidArgumentException('Pembagian dengan nol.');
        }

        return self::round(bcdiv($a, $b, $scale + 6), $scale);
    }

    public static function cmp(string $a, string $b, int $scale = self::SCALE): int
    {
        return bccomp($a, $b, $scale);
    }

    public static function isZero(string $a, int $scale = self::SCALE): bool
    {
        return bccomp($a, '0', $scale) === 0;
    }

    public static function neg(string $a): string
    {
        return self::stripNegativeZero(bcmul($a, '-1', self::SCALE));
    }

    public static function abs(string $a): string
    {
        return ltrim($a, '-');
    }

    public static function max(string $a, string $b): string
    {
        return self::cmp($a, $b) >= 0 ? $a : $b;
    }

    public static function min(string $a, string $b): string
    {
        return self::cmp($a, $b) <= 0 ? $a : $b;
    }

    private static function stripNegativeZero(string $v): string
    {
        return preg_match('/^-0(\.0+)?$/', $v) ? ltrim($v, '-') : $v;
    }
}
