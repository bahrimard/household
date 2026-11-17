<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

use DateTimeImmutable;

/** Pembacaan nilai sel impor (tanggal, jumlah, tipe) dan hash deteksi duplikat. Murni, tanpa framework. */
final class ImportParsing
{
    /** Kolom target yang dapat dipetakan pada wizard impor. */
    public const FIELDS = [
        'date' => 'Tanggal',
        'description' => 'Deskripsi',
        'amount' => 'Jumlah',
        'type' => 'Tipe (pemasukan/pengeluaran/transfer)',
        'account' => 'Akun kas/bank',
        'category' => 'Kategori (kode atau nama akun)',
        'reference' => 'Nomor referensi',
    ];

    /** @return string|null tanggal Y-m-d atau null bila tidak dikenali */
    public static function date(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y', '!d.m.Y', '!Y/m/d', '!d/m/y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    /**
     * Jumlah dari format Indonesia (1.500.000,50), internasional (1,500,000.50), atau polos.
     * Tanda minus / tanda kurung akuntansi (1.000) menghasilkan nilai negatif.
     *
     * @return string|null desimal bertanda atau null bila tidak valid
     */
    public static function amount(string $value): ?string
    {
        $v = trim(str_ireplace(['Rp', 'IDR', ' '], '', $value));
        if ($v === '') {
            return null;
        }
        $negative = false;
        if (preg_match('/^\((.*)\)$/', $v, $m)) {
            $negative = true;
            $v = $m[1];
        }
        if (str_starts_with($v, '-')) {
            $negative = ! $negative;
            $v = substr($v, 1);
        } elseif (str_starts_with($v, '+')) {
            $v = substr($v, 1);
        }
        if ($v === '' || ! preg_match('/^[\d.,]+$/', $v)) {
            return null;
        }

        $lastDot = strrpos($v, '.');
        $lastComma = strrpos($v, ',');
        if ($lastDot !== false && $lastComma !== false) {
            // Pemisah desimal = yang muncul terakhir.
            $decimalSep = $lastDot > $lastComma ? '.' : ',';
            $thousandSep = $decimalSep === '.' ? ',' : '.';
            $v = str_replace($thousandSep, '', $v);
            $v = str_replace($decimalSep, '.', $v);
        } elseif ($lastComma !== false) {
            $v = substr_count($v, ',') > 1 || preg_match('/^\d{1,3}(,\d{3})+$/', $v) ? str_replace(',', '', $v) : str_replace(',', '.', $v);
        } elseif ($lastDot !== false) {
            // "1.500.000" atau "1.500" (tepat 3 digit setelah titik, bagian bulat bukan 0) = ribuan.
            if (substr_count($v, '.') > 1 || (preg_match('/^[1-9]\d{0,2}\.\d{3}$/', $v) === 1)) {
                $v = str_replace('.', '', $v);
            }
        }

        if (! preg_match('/^\d{1,16}(\.\d{1,4})?$/', $v)) {
            return null;
        }
        $v = bcadd($v, '0', 4);

        return $negative && bccomp($v, '0', 4) !== 0 ? '-'.$v : $v;
    }

    /** @return string|null income|expense|transfer */
    public static function type(string $value): ?string
    {
        return match (mb_strtolower(trim($value))) {
            'income', 'pemasukan', 'masuk', 'kredit', 'cr', 'credit' => 'income',
            'expense', 'pengeluaran', 'keluar', 'debit', 'db', 'dr' => 'expense',
            'transfer', 'pindah', 'pindah dana' => 'transfer',
            default => null,
        };
    }

    /** Hash duplikat: tanggal | jumlah bertanda (pengeluaran negatif) | deskripsi | akun (PRD §6.7). */
    public static function hash(string $date, string $amount, string $description, string $account): string
    {
        $amount = bcadd($amount, '0', 4);
        $description = mb_strtolower(preg_replace('/\s+/', ' ', trim($description)) ?? '');

        return hash('sha256', implode('|', [$date, $amount, $description, mb_strtolower(trim($account))]));
    }
}
