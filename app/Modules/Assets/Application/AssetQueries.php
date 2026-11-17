<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Assets\Models\Asset;
use App\Shared\Domain\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kueri baca aset: daftar berfilter, nilai buku per tanggal, ringkasan per kategori, dan tren.
 * Nilai buku di sini = biaya - jumlah baris jadwal yang periodenya berakhir pada atau sebelum tanggal acuan
 * (nilai buku menurut jadwal); aset yang sudah dilepas tidak lagi dihitung.
 * Semua kueri sudah dibatasi pada rumah tangga dan pada aset yang boleh dilihat pengguna (privat hanya untuk pemilik).
 */
final class AssetQueries
{
    public function __construct(private readonly AssetAccess $access) {}

    /**
     * @param  array<string, mixed>  $filters  category_id, status, q, as_of
     * @return Builder<Asset>
     */
    public function query(string $householdId, string $userId, array $filters = [], ?string $asOf = null): Builder
    {
        $asOf ??= CarbonImmutable::now()->format('Y-m-d');
        $accumulated = DB::table('depreciation_schedules')->where('period_end', '<=', $asOf)->groupBy('asset_id')->selectRaw('asset_id, SUM(amount) AS acc');

        $query = Asset::query()
            ->join('asset_categories as c', 'c.id', '=', 'assets.category_id')
            ->leftJoinSub($accumulated, 's', 's.asset_id', '=', 'assets.id')
            ->where('assets.household_id', $householdId)
            ->select('assets.*', 'c.name as category_name', DB::raw('COALESCE(s.acc, 0) AS accumulated_at'));
        $this->access->visible($query, $userId);

        if (($filters['category_id'] ?? '') !== '') {
            $query->where('assets.category_id', $filters['category_id']);
        }
        if (($filters['status'] ?? '') !== '') {
            $query->where('assets.status', $filters['status']);
        }
        if (($filters['q'] ?? '') !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], (string) $filters['q']).'%';
            $query->where(fn ($q) => $q->where('assets.name', 'ilike', $like)->orWhere('assets.serial_number', 'ilike', $like)->orWhere('assets.location', 'ilike', $like));
        }

        return $query->orderBy('assets.name')->orderBy('assets.id');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Asset>
     */
    public function paginate(string $householdId, string $userId, array $filters, int $perPage = 25, ?string $asOf = null): LengthAwarePaginator
    {
        return $this->query($householdId, $userId, $filters, $asOf)->paginate($perPage)->withQueryString();
    }

    /**
     * Baris register untuk laporan/ekspor.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, string|null>>
     */
    public function register(string $householdId, string $userId, array $filters = [], ?string $asOf = null): Collection
    {
        $asOf ??= CarbonImmutable::now()->format('Y-m-d');

        return $this->query($householdId, $userId, $filters, $asOf)->get()->map(fn (Asset $a) => $this->row($a));
    }

    /** @return array<string, string|null> */
    public function row(Asset $a): array
    {
        $accumulated = Decimal::normalize((string) $a->getAttribute('accumulated_at'));
        $book = $a->isActive() ? Decimal::sub($a->acquisition_cost, $accumulated) : '0.0000';

        return [
            'id' => $a->id, 'name' => $a->name, 'category' => (string) $a->getAttribute('category_name'), 'status' => $a->status,
            'serial_number' => $a->serial_number, 'location' => $a->location, 'acquisition_date' => $a->acquisition_date->format('Y-m-d'),
            'acquisition_cost' => $a->acquisition_cost, 'salvage_value' => $a->salvage_value, 'useful_life_months' => (string) $a->useful_life_months,
            'depreciation_method' => $a->depreciation_method, 'accumulated' => $a->isActive() ? $accumulated : '0.0000', 'book_value' => $book, 'currency' => $a->currency,
        ];
    }

    /**
     * Ringkasan aset aktif pada tanggal tertentu.
     *
     * @return array{count: int, total_cost: string, total_accumulated: string, total_book_value: string}
     */
    public function summary(string $householdId, string $userId, ?string $asOf = null): array
    {
        $totals = ['count' => 0, 'total_cost' => '0.0000', 'total_accumulated' => '0.0000', 'total_book_value' => '0.0000'];
        foreach ($this->register($householdId, $userId, ['status' => Asset::ACTIVE], $asOf) as $r) {
            $totals['count']++;
            $totals['total_cost'] = Decimal::add($totals['total_cost'], (string) $r['acquisition_cost']);
            $totals['total_accumulated'] = Decimal::add($totals['total_accumulated'], (string) $r['accumulated']);
            $totals['total_book_value'] = Decimal::add($totals['total_book_value'], (string) $r['book_value']);
        }

        return $totals;
    }

    /**
     * Nilai aset aktif per kategori.
     *
     * @return list<array{category: string, count: int, cost: string, accumulated: string, book_value: string}>
     */
    public function byCategory(string $householdId, string $userId, ?string $asOf = null): array
    {
        $groups = [];
        foreach ($this->register($householdId, $userId, ['status' => Asset::ACTIVE], $asOf) as $r) {
            $name = (string) $r['category'];
            $groups[$name] ??= ['category' => $name, 'count' => 0, 'cost' => '0.0000', 'accumulated' => '0.0000', 'book_value' => '0.0000'];
            $groups[$name]['count']++;
            $groups[$name]['cost'] = Decimal::add($groups[$name]['cost'], (string) $r['acquisition_cost']);
            $groups[$name]['accumulated'] = Decimal::add($groups[$name]['accumulated'], (string) $r['accumulated']);
            $groups[$name]['book_value'] = Decimal::add($groups[$name]['book_value'], (string) $r['book_value']);
        }
        ksort($groups);

        return array_values($groups);
    }

    /**
     * Tren total nilai buku akhir bulan untuk $months bulan terakhir (termasuk bulan acuan).
     *
     * @return list<array{date: string, book_value: string, cost: string}>
     */
    public function trend(string $householdId, string $userId, int $months = 6, ?string $asOf = null): array
    {
        $end = CarbonImmutable::parse($asOf ?? 'now');
        $series = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $date = $end->subMonthsNoOverflow($i)->endOfMonth()->format('Y-m-d');
            if ($i === 0 && $date > $end->format('Y-m-d')) {
                $date = $end->format('Y-m-d');
            }
            $series[] = ['date' => $date] + $this->totalsAt($householdId, $userId, $date);
        }

        return $series;
    }

    /** @return array{book_value: string, cost: string} aset yang sudah diperoleh dan belum dilepas pada tanggal itu */
    private function totalsAt(string $householdId, string $userId, string $date): array
    {
        $accumulated = DB::table('depreciation_schedules')->where('period_end', '<=', $date)->groupBy('asset_id')->selectRaw('asset_id, SUM(amount) AS acc');
        $query = Asset::query()
            ->leftJoinSub($accumulated, 's', 's.asset_id', '=', 'assets.id')
            ->where('assets.household_id', $householdId)
            ->where('assets.acquisition_date', '<=', $date)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('asset_disposals as d')->whereColumn('d.asset_id', 'assets.id')->where('d.disposed_on', '<=', $date));
        $this->access->visible($query, $userId);
        $row = $query->selectRaw('COALESCE(SUM(assets.acquisition_cost), 0) AS cost, COALESCE(SUM(assets.acquisition_cost - COALESCE(s.acc, 0)), 0) AS book')->first();

        return ['cost' => Decimal::normalize((string) ($row?->getAttribute('cost') ?? '0')), 'book_value' => Decimal::normalize((string) ($row?->getAttribute('book') ?? '0'))];
    }
}
