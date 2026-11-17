<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Assets\Domain\DepreciationMethod;
use App\Modules\Assets\Models\Asset;
use App\Shared\Domain\Decimal;
use Illuminate\Support\Facades\DB;

/** Tabel untuk ekspor XLSX/CSV dan laporan: register aset dan jadwal penyusutan (hanya aset yang boleh dilihat pengguna). */
final class ExportService
{
    public function __construct(private readonly AssetQueries $queries, private readonly AssetAccess $access) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{headers: list<string>, rows: list<list<scalar|null>>, sheet: string}
     */
    public function register(string $householdId, string $userId, array $filters = [], ?string $asOf = null): array
    {
        $rows = [];
        foreach ($this->queries->register($householdId, $userId, $filters, $asOf) as $r) {
            $rows[] = [
                $r['name'], $r['category'], $r['status'], $r['serial_number'], $r['location'], $r['acquisition_date'], $r['acquisition_cost'],
                $r['salvage_value'], (int) $r['useful_life_months'], DepreciationMethod::tryFrom((string) $r['depreciation_method'])?->label() ?? $r['depreciation_method'],
                $r['accumulated'], $r['book_value'], $r['currency'],
            ];
        }

        return [
            'headers' => ['Nama', 'Kategori', 'Status', 'No. seri', 'Lokasi', 'Tanggal perolehan', 'Biaya perolehan', 'Nilai residu', 'Umur manfaat (bulan)', 'Metode', 'Akumulasi penyusutan', 'Nilai buku', 'Mata uang'],
            'rows' => $rows, 'sheet' => 'Register aset',
        ];
    }

    /**
     * @return array{headers: list<string>, rows: list<list<scalar|null>>, sheet: string}
     */
    public function schedule(string $householdId, string $userId, ?string $assetId = null): array
    {
        $visible = $this->access->visible(Asset::query()->where('assets.household_id', $householdId), $userId)
            ->when($assetId !== null, fn ($q) => $q->where('assets.id', $assetId))->select('assets.id');

        $rows = [];
        $data = DB::table('depreciation_schedules as d')->join('assets as a', 'a.id', '=', 'd.asset_id')
            ->where('d.household_id', $householdId)->whereIn('d.asset_id', $visible)
            ->orderBy('a.name')->orderBy('d.asset_id')->orderBy('d.period_no')
            ->get(['a.name', 'd.period_no', 'd.period_start', 'd.period_end', 'd.amount', 'd.accumulated', 'd.book_value_after', 'd.status', 'd.skip_reason']);
        foreach ($data as $d) {
            $rows[] = [
                (string) $d->name, (int) $d->period_no, (string) $d->period_start, (string) $d->period_end, Decimal::normalize((string) $d->amount),
                Decimal::normalize((string) $d->accumulated), Decimal::normalize((string) $d->book_value_after), (string) $d->status, $d->skip_reason,
            ];
        }

        return [
            'headers' => ['Aset', 'Periode ke', 'Mulai', 'Akhir', 'Penyusutan', 'Akumulasi', 'Nilai buku setelahnya', 'Status', 'Keterangan'],
            'rows' => $rows, 'sheet' => 'Jadwal penyusutan',
        ];
    }
}
