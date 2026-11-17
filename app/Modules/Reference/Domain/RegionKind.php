<?php

declare(strict_types=1);

namespace App\Modules\Reference\Domain;

/** Jenis satuan wilayah administrasi pemerintahan (Kepmendagri 300.2.2-2138/2430 Tahun 2025). */
enum RegionKind: string
{
    case Provinsi = 'provinsi';
    case Kabupaten = 'kabupaten';
    case Kota = 'kota';
    case Kecamatan = 'kecamatan';
    case Kelurahan = 'kelurahan';
    case Desa = 'desa';

    /** Tingkat hierarki: 1 provinsi, 2 kabupaten/kota, 3 kecamatan, 4 kelurahan/desa. */
    public function level(): int
    {
        return match ($this) {
            self::Provinsi => 1,
            self::Kabupaten, self::Kota => 2,
            self::Kecamatan => 3,
            self::Kelurahan, self::Desa => 4,
        };
    }
}
