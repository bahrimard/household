<?php

declare(strict_types=1);

namespace App\Modules\Reference\Infrastructure;

use App\Modules\Reference\Contracts\PostalCodeDirectory;
use App\Modules\Reference\Data\PostalCodeMatch;
use App\Modules\Reference\Domain\RegionCode;
use Illuminate\Support\Facades\DB;

final class EloquentPostalCodeDirectory implements PostalCodeDirectory
{
    private const MAX_LIMIT = 500;

    public function __construct(private readonly ReferenceCache $cache) {}

    public function forVillage(string $villageCode): array
    {
        if (! RegionCode::isValid($villageCode) || RegionCode::of($villageCode)->level() !== 4) {
            return [];
        }

        $rows = $this->cache->rows(
            'postal.village.'.$villageCode,
            fn () => DB::table('ref_postal_codes')->where('village_code', $villageCode)->orderBy('postal_code')->get(['postal_code'])->all(),
        );

        return array_values(array_map(fn ($r) => (string) $r->postal_code, $rows));
    }

    public function villagesFor(string $postalCode, int $limit = 100): array
    {
        if (preg_match('/^[0-9]{5}$/', $postalCode) !== 1) {
            return [];
        }
        $limit = max(1, min($limit, self::MAX_LIMIT));

        $rows = $this->cache->rows(
            'postal.code.'.$postalCode.'.'.$limit,
            function () use ($postalCode, $limit) {
                $villages = DB::table('ref_postal_codes as p')
                    ->join('ref_regions as r', 'r.code', '=', 'p.village_code')
                    ->where('p.postal_code', $postalCode)
                    ->where('r.is_active', true)
                    ->orderBy('p.village_code')
                    ->limit($limit)
                    ->pluck('p.village_code')
                    ->all();
                if ($villages === []) {
                    return [];
                }

                $lineages = [];
                $wanted = [];
                foreach ($villages as $village) {
                    $lineages[$village] = RegionCode::of((string) $village)->lineage();
                    foreach ($lineages[$village] as $code) {
                        $wanted[$code] = true;
                    }
                }
                $names = DB::table('ref_regions')->whereIn('code', array_keys($wanted))->pluck('name', 'code')->all();

                // Cache hanya menyimpan skalar: rantai disimpan sebagai teks bersekat "|" (nama wilayah tak memuat "|").
                return array_map(fn (string $village) => (object) [
                    'village_code' => $village,
                    'path_codes' => implode('|', $lineages[$village]),
                    'path_names' => implode('|', array_map(fn (string $c) => str_replace('|', ' ', (string) ($names[$c] ?? $c)), $lineages[$village])),
                ], array_map('strval', $villages));
            },
        );

        return array_values(array_map(fn ($r) => new PostalCodeMatch(
            $postalCode,
            (string) $r->village_code,
            explode('|', (string) $r->path_codes),
            explode('|', (string) $r->path_names),
        ), $rows));
    }

    public function countVillagesFor(string $postalCode): int
    {
        if (preg_match('/^[0-9]{5}$/', $postalCode) !== 1) {
            return 0;
        }

        return DB::table('ref_postal_codes as p')
            ->join('ref_regions as r', 'r.code', '=', 'p.village_code')
            ->where('p.postal_code', $postalCode)
            ->where('r.is_active', true)
            ->count();
    }
}
