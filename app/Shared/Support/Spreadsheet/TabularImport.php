<?php

declare(strict_types=1);

namespace App\Shared\Support\Spreadsheet;

use InvalidArgumentException;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/** Membaca baris pertama sebagai header lalu baris data sebagai array asosiatif (string). */
final class TabularImport
{
    public const MAX_ROWS = 20000;

    /**
     * @return array{headers: list<string>, rows: list<array<string, string>>}
     */
    public static function read(string $path, string $extension, int $maxRows = self::MAX_ROWS): array
    {
        $extension = strtolower($extension);
        $reader = match ($extension) {
            'xlsx' => new XlsxReader,
            'csv' => new CsvReader,
            default => throw new InvalidArgumentException('Format berkas harus XLSX atau CSV.'),
        };

        $reader->open($path);
        $headers = [];
        $rows = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $i => $row) {
                    $cells = array_map(self::stringify(...), $row->toArray());
                    if ($i === 1) {
                        $headers = array_map(fn (string $h) => trim($h), $cells);

                        continue;
                    }
                    if (array_filter($cells, fn (string $c) => $c !== '') === []) {
                        continue; // lewati baris kosong
                    }
                    if (count($rows) >= $maxRows) {
                        throw new InvalidArgumentException("Berkas melebihi batas {$maxRows} baris.");
                    }
                    $assoc = [];
                    foreach ($headers as $idx => $h) {
                        $assoc[$h !== '' ? $h : 'kolom_'.($idx + 1)] = $cells[$idx] ?? '';
                    }
                    $rows[] = $assoc;
                }
                break; // hanya sheet pertama
            }
        } finally {
            $reader->close();
        }

        return ['headers' => array_values(array_filter($headers, fn (string $h) => $h !== '')), 'rows' => $rows];
    }

    private static function stringify(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_float($value)) {
            // Hindari notasi ilmiah dan galat float pada angka dari Excel.
            return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
        }

        return trim((string) $value);
    }
}
