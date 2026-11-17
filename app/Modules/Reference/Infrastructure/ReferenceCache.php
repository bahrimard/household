<?php

declare(strict_types=1);

namespace App\Modules\Reference\Infrastructure;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Cache data acuan dengan nomor versi: setiap pemuatan data menaikkan versi sehingga semua kunci lama
 * kedaluwarsa sekaligus (tanpa tag cache, jadi jalan di semua driver).
 *
 * Yang disimpan HANYA array skalar. Laravel 13 menolak meng-unserialize objek dari cache
 * (`cache.serializable_classes = false`), sehingga objek (mis. DTO Data) akan kembali sebagai
 * __PHP_Incomplete_Class pada store yang menserialisasi (redis, file, database).
 */
final class ReferenceCache
{
    private const VERSION_KEY = 'reference.version';

    private const TTL_SECONDS = 86400;

    public function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }

    public function bump(): void
    {
        try {
            Cache::forever(self::VERSION_KEY, $this->version() + 1);
        } catch (\Throwable) {
            // Cache belum tersedia (mis. tabel cache belum dimigrasi): data tetap termuat, cache lama kedaluwarsa sendiri.
        }
    }

    /**
     * Hasil query (baris) yang di-cache sebagai array skalar lalu dikembalikan sebagai objek biasa.
     *
     * @param  Closure(): list<object>  $query
     * @return list<object>
     */
    public function rows(string $key, Closure $query): array
    {
        /** @var list<array<string, mixed>> $cached */
        $cached = Cache::remember(
            'reference.v'.$this->version().'.'.$key,
            self::TTL_SECONDS,
            fn () => array_map(fn (object $row) => (array) $row, $query()),
        );

        return array_map(fn (array $row) => (object) $row, $cached);
    }
}
