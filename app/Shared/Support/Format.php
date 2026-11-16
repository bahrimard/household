<?php

declare(strict_types=1);

namespace App\Shared\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** Pemformat tampilan (tanpa float, untuk uang). Format Indonesia: titik ribuan, koma desimal. */
final class Format
{
    /** Mata uang tanpa pecahan pada tampilan sehari-hari. */
    private const ZERO_DECIMAL = ['IDR', 'JPY', 'KRW', 'VND'];

    public static function money(string $amount, string $currency = 'IDR'): string
    {
        $decimals = in_array($currency, self::ZERO_DECIMAL, true) ? 0 : 2;
        $rounded = bcadd($amount, '0', 6);
        $negative = str_starts_with($rounded, '-');
        $rounded = ltrim($rounded, '-');
        $half = '0.'.str_repeat('0', $decimals).'5';
        $rounded = bcadd($rounded, $half, $decimals + 1);
        $rounded = bcadd($rounded, '0', $decimals);

        [$int, $frac] = array_pad(explode('.', $rounded), 2, '');
        $int = strrev(implode('.', str_split(strrev($int), 3)));
        $text = $int.($decimals > 0 ? ','.$frac : '');
        $sign = $negative && bccomp($rounded, '0', $decimals) !== 0 ? '-' : '';

        return $sign.($currency === 'IDR' ? 'Rp ' : $currency.' ').$text;
    }

    public static function date(CarbonInterface|string|null $date, string $format = 'd M Y'): string
    {
        if ($date === null || $date === '') {
            return '—';
        }
        $date = $date instanceof CarbonInterface ? $date : Carbon::parse($date);

        return $date->translatedFormat($format);
    }
}
