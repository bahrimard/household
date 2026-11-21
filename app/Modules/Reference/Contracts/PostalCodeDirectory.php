<?php

declare(strict_types=1);

namespace App\Modules\Reference\Contracts;

/** Kontrak baca kode pos per kelurahan/desa (kode wilayah Kemendagri 13 karakter). */
interface PostalCodeDirectory
{
    /**
     * Kode pos yang dikenal untuk sebuah kelurahan/desa, urut naik. Kosong bila kode bukan tingkat kelurahan/desa,
     * tidak dikenal, atau belum ada datanya.
     *
     * @return list<string>
     */
    public function forVillage(string $villageCode): array;
}
