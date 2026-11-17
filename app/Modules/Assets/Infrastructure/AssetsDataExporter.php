<?php

declare(strict_types=1);

namespace App\Modules\Assets\Infrastructure;

use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use Illuminate\Support\Facades\DB;

/** Ekspor data pribadi (PRD §16.3): aset yang dimiliki person pengguna, serta valuasi/pemeliharaan yang dicatatnya. */
final class AssetsDataExporter implements PersonalDataExporter
{
    private const LIMIT = 5000;

    public function __construct(private readonly PersonDirectory $people) {}

    public function key(): string
    {
        return 'assets';
    }

    public function export(string $userId): array
    {
        $personId = $this->people->personIdForUser($userId);

        return [
            'owned_assets' => $personId === null ? [] : DB::table('asset_owners as o')->join('assets as a', 'a.id', '=', 'o.asset_id')
                ->where('o.person_id', $personId)->orderBy('a.acquisition_date')->limit(self::LIMIT)
                ->get(['a.id', 'a.household_id', 'a.name', 'a.description', 'a.serial_number', 'a.location', 'a.acquisition_date', 'a.acquisition_cost', 'a.currency', 'a.status', 'a.classification', 'o.ownership_percent', 'a.notes'])->all(),
            'valuations_recorded' => DB::table('asset_valuations')->where('created_by', $userId)->orderBy('valued_on')->limit(self::LIMIT)
                ->get(['id', 'asset_id', 'valued_on', 'type', 'amount', 'source', 'notes'])->all(),
            'maintenance_recorded' => DB::table('asset_maintenance_records')->where('created_by', $userId)->orderBy('performed_on')->limit(self::LIMIT)
                ->get(['id', 'asset_id', 'performed_on', 'description', 'cost', 'vendor', 'next_due_on'])->all(),
        ];
    }
}
