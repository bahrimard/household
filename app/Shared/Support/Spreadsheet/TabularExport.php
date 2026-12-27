<?php

declare(strict_types=1);

namespace App\Shared\Support\Spreadsheet;

use InvalidArgumentException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Ekspor tabel ke XLSX atau CSV (PRD §6.7). Menulis streaming ke berkas sementara lalu mengirimnya.
 *
 * Aman terhadap formula injection: sel teks yang diawali `= + - @` diberi awalan apostrof
 * agar Excel tidak menjalankannya sebagai rumus. Angka (int/float/string numerik murni yang
 * dikirim sebagai int|float) dibiarkan; uang sebaiknya dikirim sebagai string desimal.
 */
final class TabularExport
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     */
    public static function download(string $filename, string $format, array $headers, iterable $rows, string $sheetName = 'Data'): BinaryFileResponse
    {
        $path = self::write($format, $headers, $rows, $sheetName);
        $name = pathinfo($filename, PATHINFO_FILENAME).'.'.$format;

        $response = response()->download($path, $name, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);

        // Isi ekspor adalah data keuangan/pribadi: jangan pernah disimpan oleh cache bersama (BinaryFileResponse bawaannya "public").
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     * @return string path berkas sementara
     */
    public static function write(string $format, array $headers, iterable $rows, string $sheetName = 'Data'): string
    {
        if (! in_array($format, ['xlsx', 'csv'], true)) {
            throw new InvalidArgumentException("Format ekspor tidak didukung: {$format}");
        }

        $path = tempnam(sys_get_temp_dir(), 'hh-export-');
        if ($path === false) {
            throw new \RuntimeException('Tidak dapat membuat berkas sementara.');
        }

        if ($format === 'xlsx') {
            $writer = new XlsxWriter;
            $writer->openToFile($path);
            $writer->getCurrentSheet()->setName(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $sheetName) ?: 'Data', 0, 31));
        } else {
            $writer = new CsvWriter;
            $writer->openToFile($path);
        }

        $writer->addRow(Row::fromValues(array_map(self::cell(...), $headers)));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_map(self::cell(...), array_values($row))));
        }
        $writer->close();

        return $path;
    }

    private static function cell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }
}
