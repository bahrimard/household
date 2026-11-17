<?php

declare(strict_types=1);

namespace App\Modules\Reference\Application;

use App\Modules\Reference\Domain\RegionCode;
use App\Modules\Reference\Infrastructure\ReferenceCache;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mengimpor snapshot wilayah (CSV `kode,nama`, boleh .gz) secara idempotent:
 *  - setiap kode divalidasi (format, tidak ganda, induk ada di snapshot) SEBELUM database disentuh;
 *  - upsert menurut kode: nama diperbarui, id tetap;
 *  - satuan yang hilang dari snapshot dinonaktifkan (tidak dihapus) supaya alamat lama tetap valid;
 *  - snapshot yang menyusut lebih dari 10% ditolak kecuali dipaksa (mencegah berkas terpotong menonaktifkan semuanya).
 */
final class RegionImporter
{
    public const DEFAULT_SOURCE = 'kepmendagri-300.2.2-2430-2025';

    public function __construct(private readonly ReferenceCache $cache) {}

    public static function bundledPath(): string
    {
        return ReferenceDataLoader::dataPath('regions.csv.gz');
    }

    /** Apakah snapshot ini sudah persis yang terakhir dimuat (sha256 sama dan data wilayah ada). */
    public function isCurrent(string $path): bool
    {
        $hash = is_file($path) ? hash_file('sha256', $path) : false;

        return $hash !== false
            && DB::table('ref_datasets')->where('key', 'regions')->value('checksum') === $hash
            && DB::table('ref_regions')->where('is_active', true)->exists();
    }

    /**
     * @return array{total: int, levels: array<int, int>, activated: int, deactivated: int}
     */
    public function import(string $path, string $source = self::DEFAULT_SOURCE, bool $force = false): array
    {
        $rows = $this->read($path);
        $levels = $this->validate($rows);

        $existingActive = DB::table('ref_regions')->where('is_active', true)->count();
        if (! $force && $existingActive > 0 && count($rows) < (int) floor($existingActive * 0.9)) {
            throw new DomainRuleViolation(sprintf('Snapshot menyusut dari %d ke %d satuan; gunakan --force bila memang disengaja.', $existingActive, count($rows)));
        }

        $now = Carbon::now();
        $deactivated = 0;

        DB::transaction(function () use ($rows, $source, $now, $path, &$deactivated) {
            foreach (array_chunk($rows, 1000, true) as $chunk) {
                $batch = [];
                foreach ($chunk as $code => $name) {
                    $code = (string) $code; // kunci array numerik ('11') menjadi int
                    $parsed = RegionCode::of($code);
                    $batch[] = [
                        'id' => (string) Str::uuid7(),
                        'code' => $code,
                        'parent_code' => $parsed->parent()?->value,
                        'level' => $parsed->level(),
                        'kind' => $parsed->kind()->value,
                        'name' => $name,
                        'is_active' => true,
                        'source' => $source,
                        'deactivated_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                DB::table('ref_regions')->upsert($batch, ['code'], ['parent_code', 'level', 'kind', 'name', 'is_active', 'source', 'deactivated_at', 'updated_at']);
            }

            // Satuan aktif yang tidak ada di snapshot ini dinonaktifkan (bukan dihapus).
            $keep = array_flip(array_map('strval', array_keys($rows)));
            $stale = array_values(array_filter(
                DB::table('ref_regions')->where('is_active', true)->pluck('code')->all(),
                fn ($code) => ! isset($keep[(string) $code]),
            ));
            foreach (array_chunk($stale, 1000) as $codes) {
                $deactivated += DB::table('ref_regions')->whereIn('code', $codes)
                    ->update(['is_active' => false, 'deactivated_at' => $now, 'updated_at' => $now]);
            }

            DB::table('ref_datasets')->where('key', 'regions')->update([
                'row_count' => count($rows), 'loaded_at' => $now, 'updated_at' => $now, 'checksum' => hash_file('sha256', $path) ?: null,
            ]);
        });

        $this->cache->bump();

        return ['total' => count($rows), 'levels' => $levels, 'activated' => count($rows), 'deactivated' => $deactivated];
    }

    /**
     * @return array<string, string> kode => nama, urut dari provinsi ke bawah
     */
    public function read(string $path): array
    {
        $handle = str_ends_with($path, '.gz') ? @gzopen($path, 'rb') : @fopen($path, 'rb');
        if ($handle === false) {
            throw new DomainRuleViolation('Berkas snapshot wilayah tidak dapat dibaca: '.$path);
        }

        $rows = [];
        try {
            while (($line = str_ends_with($path, '.gz') ? gzgets($handle) : fgets($handle)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                $cols = str_getcsv($line, ',', '"', '');
                if (count($cols) !== 2) {
                    throw new DomainRuleViolation('Baris snapshot wilayah tidak valid: '.$line);
                }
                [$code, $name] = [trim($cols[0]), trim($cols[1])];
                if (isset($rows[$code])) {
                    throw new DomainRuleViolation('Kode wilayah ganda pada snapshot: '.$code);
                }
                $rows[$code] = $name;
            }
        } finally {
            str_ends_with($path, '.gz') ? gzclose($handle) : fclose($handle);
        }

        uksort($rows, fn ($a, $b) => $this->sortKey((string) $a) <=> $this->sortKey((string) $b));

        return $rows;
    }

    /**
     * @param  array<string, string>  $rows
     * @return array<int, int> jumlah per tingkat
     */
    private function validate(array $rows): array
    {
        if ($rows === []) {
            throw new DomainRuleViolation('Snapshot wilayah kosong.');
        }

        $levels = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
        foreach ($rows as $code => $name) {
            $code = (string) $code;
            $parsed = RegionCode::of($code);
            if ($name === '' || mb_strlen($name) > 100) {
                throw new DomainRuleViolation('Nama wilayah kosong atau lebih dari 100 karakter pada kode '.$code);
            }
            $parent = $parsed->parent();
            if ($parent !== null && ! isset($rows[$parent->value])) {
                throw new DomainRuleViolation(sprintf('Kode %s tidak punya induk (%s) pada snapshot.', $code, $parent->value));
            }
            $levels[$parsed->level()]++;
        }

        return $levels;
    }

    private function sortKey(string $code): string
    {
        // Pad tiap segmen agar urutan numerik, induk selalu mendahului anak.
        return implode('.', array_map(fn (string $s) => str_pad($s, 4, '0', STR_PAD_LEFT), explode('.', $code)));
    }
}
