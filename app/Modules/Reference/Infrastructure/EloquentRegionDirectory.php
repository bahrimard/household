<?php

declare(strict_types=1);

namespace App\Modules\Reference\Infrastructure;

use App\Modules\Reference\Contracts\RegionDirectory;
use App\Modules\Reference\Data\RegionPath;
use App\Modules\Reference\Data\RegionView;
use App\Modules\Reference\Domain\RegionCode;
use App\Modules\Reference\Domain\RegionSelection;
use Illuminate\Support\Facades\DB;

final class EloquentRegionDirectory implements RegionDirectory
{
    private const MAX_LIMIT = 50;

    public function __construct(private readonly ReferenceCache $cache) {}

    public function provinces(): array
    {
        return array_map($this->view(...), $this->cache->rows(
            'regions.provinces',
            fn () => DB::table('ref_regions')->where('level', 1)->where('is_active', true)->orderBy('code')->get()->all(),
        ));
    }

    public function children(string $parentCode): array
    {
        if (! RegionCode::isValid($parentCode)) {
            return [];
        }

        return array_map($this->view(...), $this->cache->rows(
            'regions.children.'.$parentCode,
            fn () => DB::table('ref_regions')->where('parent_code', $parentCode)->where('is_active', true)->orderBy('name')->orderBy('code')->get()->all(),
        ));
    }

    public function find(string $code): ?RegionView
    {
        if (! RegionCode::isValid($code)) {
            return null;
        }

        $row = DB::table('ref_regions')->where('code', $code)->first();

        return $row === null ? null : $this->view($row);
    }

    public function path(string $code): ?RegionPath
    {
        if (! RegionCode::isValid($code)) {
            return null;
        }

        $lineage = RegionCode::of($code)->lineage();
        $rows = DB::table('ref_regions')->whereIn('code', $lineage)->orderBy('level')->get()->all();
        if (count($rows) !== count($lineage)) {
            return null;
        }

        return new RegionPath(array_map($this->view(...), $rows));
    }

    public function search(string $query, ?int $level = null, ?string $underCode = null, int $limit = 20): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }
        if ($underCode !== null && ! RegionCode::isValid($underCode)) {
            return [];
        }

        $needle = mb_strtolower($query);
        $like = '%'.$this->escapeLike($needle).'%';
        $prefix = $this->escapeLike($needle).'%';

        $q = DB::table('ref_regions')->where('is_active', true)->whereRaw('lower(name) like ?', [$like]);
        if ($level !== null) {
            $q->where('level', $level);
        }
        if ($underCode !== null) {
            $q->where('code', 'like', $this->escapeLike($underCode).'.%');
        }

        // Awalan nama didahulukan, lalu tingkat tertinggi (provinsi dulu), lalu nama.
        $rows = $q->orderByRaw('CASE WHEN lower(name) LIKE ? THEN 0 ELSE 1 END', [$prefix])
            ->orderBy('level')->orderBy('name')->orderBy('code')
            ->limit(max(1, min($limit, self::MAX_LIMIT)))->get()->all();

        return array_map($this->view(...), $rows);
    }

    public function findByName(string $name, ?int $level = null, ?string $underCode = null): array
    {
        $name = trim($name);
        if ($name === '' || ($underCode !== null && ! RegionCode::isValid($underCode))) {
            return [];
        }

        $q = DB::table('ref_regions')->where('is_active', true)->whereRaw('lower(name) = ?', [mb_strtolower($name)]);
        if ($level !== null) {
            $q->where('level', $level);
        }
        if ($underCode !== null) {
            $q->where('code', 'like', $this->escapeLike($underCode).'.%');
        }

        return array_map($this->view(...), $q->orderBy('code')->limit(20)->get()->all());
    }

    public function isValidSelection(?string $province, ?string $regency = null, ?string $district = null, ?string $village = null): bool
    {
        $selection = RegionSelection::tryFrom($province, $regency, $district, $village);
        if ($selection === null) {
            return false;
        }
        if ($selection->isEmpty()) {
            return true;
        }

        $codes = $selection->values();

        return DB::table('ref_regions')->whereIn('code', $codes)->where('is_active', true)->count() === count($codes);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function view(object $row): RegionView
    {
        return new RegionView(
            code: (string) $row->code,
            name: (string) $row->name,
            level: (int) $row->level,
            kind: (string) $row->kind,
            parentCode: $row->parent_code === null ? null : (string) $row->parent_code,
            isActive: (bool) $row->is_active,
        );
    }
}
