<?php

declare(strict_types=1);

namespace App\Modules\Reference\Infrastructure;

use App\Modules\Reference\Contracts\PostalCodeDirectory;
use App\Modules\Reference\Domain\RegionCode;
use Illuminate\Support\Facades\DB;

final class EloquentPostalCodeDirectory implements PostalCodeDirectory
{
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
}
