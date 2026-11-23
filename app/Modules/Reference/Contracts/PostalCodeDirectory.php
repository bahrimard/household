<?php

declare(strict_types=1);

namespace App\Modules\Reference\Contracts;

use App\Modules\Reference\Data\PostalCodeMatch;

/** Kontrak baca kode pos per kelurahan/desa (kode wilayah Kemendagri 13 karakter) dan pencarian baliknya. */
interface PostalCodeDirectory
{
    /**
     * Kode pos yang dikenal untuk sebuah kelurahan/desa, urut naik. Kosong bila kode bukan tingkat kelurahan/desa,
     * tidak dikenal, atau belum ada datanya.
     *
     * @return list<string>
     */
    public function forVillage(string $villageCode): array;

    /**
     * Pencarian terbalik: kelurahan/desa aktif yang memakai kode pos ini (5 digit), urut kode wilayah, paling banyak
     * `$limit`. Kosong bila format salah atau kode pos tidak dikenal.
     *
     * @return list<PostalCodeMatch>
     */
    public function villagesFor(string $postalCode, int $limit = 100): array;

    /** Jumlah seluruh kelurahan/desa aktif yang memakai kode pos ini (tanpa batas), untuk mendeteksi hasil terpotong. */
    public function countVillagesFor(string $postalCode): int;
}
