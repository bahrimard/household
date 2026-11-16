<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use App\Shared\Support\Spreadsheet\TabularExport;
use App\Shared\Support\Spreadsheet\TabularImport;
use Tests\TestCase;

final class SpreadsheetTest extends TestCase
{
    public function test_ekspor_lalu_impor_xlsx_dan_csv_bolak_balik(): void
    {
        foreach (['xlsx', 'csv'] as $format) {
            $path = TabularExport::write($format, ['Tanggal', 'Deskripsi', 'Jumlah'], [
                ['2026-01-05', 'Gaji', '15000000.0000'],
                ['2026-01-06', 'Belanja, bulanan', '250000.5000'],
            ]);

            $data = TabularImport::read($path, $format);
            @unlink($path);

            $this->assertSame(['Tanggal', 'Deskripsi', 'Jumlah'], $data['headers'], $format);
            $this->assertCount(2, $data['rows'], $format);
            $this->assertSame('Belanja, bulanan', $data['rows'][1]['Deskripsi'], $format);
        }
    }

    public function test_formula_injection_dinetralkan(): void
    {
        $path = TabularExport::write('csv', ['Catatan'], [['=HYPERLINK("http://jahat")'], ['+1+1'], ['-5'], ['aman']]);
        $csv = (string) file_get_contents($path);
        @unlink($path);

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+1+1", $csv);
        $this->assertStringNotContainsString("\"'-5\"", $csv, 'angka negatif murni tidak diubah');
    }

    public function test_batas_baris_impor(): void
    {
        $path = TabularExport::write('csv', ['a'], [['1'], ['2'], ['3']]);
        $this->expectException(\InvalidArgumentException::class);
        try {
            TabularImport::read($path, 'csv', 2);
        } finally {
            @unlink($path);
        }
    }
}
