<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;

/** Parsing jumlah uang dari input pengguna menjadi string desimal presisi 4 (tanpa float). */
final class Amount
{
    public static function parse(mixed $value, string $field = 'amount'): string
    {
        if (is_float($value)) {
            // Hanya di batas input (angka JSON): langsung diformat ke teks desimal, tidak dipakai berhitung.
            $value = abs($value) < 1.0e15 ? number_format($value, 4, '.', '') : '';
        }
        $text = is_int($value) ? (string) $value : trim((string) $value);

        if (! preg_match('/^\d{1,16}(\.\d{1,4})?$/', $text)) {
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
}
