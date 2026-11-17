<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Reference\Application\RegionImporter;

/** Snapshot wilayah kecil untuk tes (data resmi 91 ribu baris terlalu besar untuk tiap tes). */
final class RegionFixture
{
    /** @var array<string, string> */
    public const ROWS = [
        '11' => 'Aceh',
        '11.01' => 'Kabupaten Aceh Selatan',
        '11.71' => 'Kota 100% Uji_X',
        '31' => 'Daerah Khusus Ibukota Jakarta',
        '31.71' => 'Kota Administrasi Jakarta Pusat',
        '31.71.01' => 'Gambir',
        '31.71.01.1001' => 'Gambir',
        '32' => 'Jawa Barat',
        '32.04' => 'Kabupaten Bandung',
        '32.04.01' => 'Ciwidey',
        '32.04.01.2001' => 'Panundaan',
        '32.73' => 'Kota Bandung',
        '32.73.01' => 'Sukasari',
        '32.73.01.1001' => 'Gegerkalong',
        '32.73.01.1002' => 'Isola',
    ];

    /** @param  array<string, string>|null  $rows */
    public static function csv(?array $rows = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'regions_').'.csv';
        $out = '';
        foreach ($rows ?? self::ROWS as $code => $name) {
            $out .= '"'.$code.'","'.str_replace('"', '""', $name).'"'."\n";
        }
        file_put_contents($path, $out);

        return $path;
    }

    /** @param  array<string, string>|null  $rows */
    public static function load(?array $rows = null): void
    {
        $path = self::csv($rows);
        try {
            app(RegionImporter::class)->import($path, force: true);
        } finally {
            @unlink($path);
        }
    }
}
