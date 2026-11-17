<?php

declare(strict_types=1);

namespace App\Modules\Reference\Contracts;

use App\Modules\Reference\Data\RegionPath;
use App\Modules\Reference\Data\RegionView;

/**
 * Kontrak baca wilayah administrasi Indonesia (provinsi → kabupaten/kota → kecamatan → kelurahan/desa).
 * Data bersifat publik dan global (bukan milik rumah tangga). Hasil di-cache; hanya satuan aktif yang
 * muncul pada daftar pilihan, tetapi `find`/`path` tetap menemukan satuan nonaktif agar data lama tetap terbaca.
 */
interface RegionDirectory
{
    /** @return list<RegionView> */
    public function provinces(): array;

    /**
     * Anak langsung dari sebuah satuan, urut nama.
     *
     * @return list<RegionView>
     */
    public function children(string $parentCode): array;

    public function find(string $code): ?RegionView;

    /** Rantai dari provinsi sampai satuan ini; null bila kode tidak dikenal. */
    public function path(string $code): ?RegionPath;

    /**
     * Cari berdasarkan nama (min. 2 karakter). `$level` 1..4 menyaring tingkat; `$underCode` membatasi pada subpohon.
     *
     * @return list<RegionView>
     */
    public function search(string $query, ?int $level = null, ?string $underCode = null, int $limit = 20): array;

    /**
     * Cari persis berdasarkan nama (tanpa peka huruf besar/kecil), untuk migrasi data teks bebas lama.
     *
     * @return list<RegionView>
     */
    public function findByName(string $name, ?int $level = null, ?string $underCode = null): array;

    /**
     * Apakah pilihan alamat bertingkat sah: tiap kode ada dan aktif, tiap kode turunan langsung dari kode di atasnya,
     * dan tidak ada celah tingkat. Semua kosong dianggap sah (alamat wilayah opsional).
     */
    public function isValidSelection(?string $province, ?string $regency = null, ?string $district = null, ?string $village = null): bool;
}
