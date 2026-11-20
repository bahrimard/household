<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Reference\Application\PostalCodeImporter;

/**
 * Kode pos PALSU untuk tes (BUKAN data resmi; angka dipilih seadanya). Memakai kelurahan/desa dari RegionFixture:
 * satu kode pos, dua kode pos (kasus pilihan ganda), dan satu tanpa data.
 */
final class PostalCodeFixture
{
    /** @var list<array{0: string, 1: string}> */
    public const ROWS = [
        ['32.73.01.1002', '99001'],   // Isola: satu kode pos (palsu)
        ['32.73.01.1001', '99002'],   // Gegerkalong: dua kode pos (palsu)
        ['32.73.01.1001', '99003'],
        ['31.71.01.1001', ''],        // Gambir: kosong di sumber, dilewati
    ];

    /** @param  list<array{0: string, 1: string}>|null  $rows */
    public static function csv(?array $rows = null, bool $header = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'postal_').'.csv';
        $out = $header ? "kode,kodepos\n" : '';
        foreach ($rows ?? self::ROWS as [$code, $postal]) {
            $out .= $code.','.$postal."\n";
        }
        file_put_contents($path, $out);

        return $path;
    }

    /** @param  list<array{0: string, 1: string}>|null  $rows */
    public static function load(?array $rows = null): void
    {
        $path = self::csv($rows);
        try {
            app(PostalCodeImporter::class)->import($path, 'fixture-palsu', force: true);
        } finally {
            @unlink($path);
        }
    }
}
