<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Assets\Domain\BookValueCalculator;
use App\Modules\Assets\Domain\DepreciationMethod;
use App\Modules\Assets\Domain\DepreciationPeriod;
use App\Modules\Assets\Domain\DepreciationScheduler;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\DepreciationSchedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Menyimpan dan membaca jadwal penyusutan sebuah aset (domain murni → baris database). */
final class DepreciationPlanner
{
    /** Membentuk jadwal penuh untuk aset yang baru dibuat. Tidak membuat baris untuk aset yang tidak disusutkan. */
    public function create(Asset $asset): int
    {
        if (! $asset->is_depreciable) {
            return 0;
        }
        $periods = DepreciationScheduler::generate(
            $asset->acquisition_cost,
            $asset->salvage_value,
            $asset->useful_life_months,
            $asset->depreciation_start->format('Y-m-d'),
            DepreciationMethod::from($asset->depreciation_method),
            $asset->declining_factor,
        );

        $now = now();
        $rows = array_map(fn (DepreciationPeriod $p) => [
            'id' => (string) Str::uuid7(), 'asset_id' => $asset->id, 'household_id' => $asset->household_id,
            'period_no' => $p->number, 'period_start' => $p->periodStart, 'period_end' => $p->periodEnd,
            'amount' => $p->amount, 'accumulated' => $p->accumulated, 'book_value_after' => $p->bookValueAfter,
            'status' => DepreciationSchedule::SCHEDULED, 'created_at' => $now, 'updated_at' => $now,
        ], $periods);
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('depreciation_schedules')->insert($chunk);
        }

        return count($rows);
    }

    /**
     * Jadwal tersimpan sebagai objek domain (semua status kecuali dilewati karena pelepasan), untuk kalkulator nilai buku.
     *
     * @return list<DepreciationPeriod>
     */
    public function periods(string $assetId): array
    {
        return DepreciationSchedule::query()->where('asset_id', $assetId)->whereIn('status', [DepreciationSchedule::SCHEDULED, DepreciationSchedule::POSTED])
            ->orderBy('period_no')->get()
            ->map(fn (DepreciationSchedule $r) => new DepreciationPeriod(
                $r->period_no, $r->period_start->format('Y-m-d'), $r->period_end->format('Y-m-d'), (string) $r->amount, (string) $r->accumulated, (string) $r->book_value_after,
            ))->values()->all();
    }

    /** @return array{accumulated: string, book_value: string} */
    public function bookValueAt(Asset $asset, string $asOf): array
    {
        return BookValueCalculator::at($asset->acquisition_cost, $this->periods($asset->id), $asOf);
    }
}
