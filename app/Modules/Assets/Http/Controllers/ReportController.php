<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Assets\Application\AssetQueries;
use App\Modules\Assets\Application\ExportService;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Shared\Support\PdfReport;
use App\Shared\Support\Spreadsheet\TabularExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Laporan dan ekspor aset (XLSX/CSV/PDF). Selalu dibatasi pada rumah tangga aktif dan aset yang boleh dilihat pengguna. */
final class ReportController extends AssetsController
{
    public function register(Request $request, AssetQueries $queries, ExportService $exports, Auditor $auditor, HouseholdDirectory $households): View|BinaryFileResponse|Response
    {
        $h = $this->household('assets.view');
        $q = $request->validate([
            'status' => ['nullable', 'in:active,sold,disposed,written_off'], 'category_id' => ['nullable', 'uuid'],
            'as_of' => ['nullable', 'date_format:Y-m-d'], 'format' => ['nullable', 'in:xlsx,csv,pdf'],
        ]);
        $household = $households->findHousehold($h);
        $asOf = $q['as_of'] ?? CarbonImmutable::now($household->timezone ?? 'UTC')->format('Y-m-d');
        $filters = array_filter(['status' => $q['status'] ?? null, 'category_id' => $q['category_id'] ?? null]);

        if (isset($q['format'])) {
            $auditor->record('assets.export', $h, 'asset_register', null, ['format' => $q['format'], 'as_of' => $asOf], $this->userId());
            if ($q['format'] === 'pdf') {
                return PdfReport::download('assets::pdf.register', [
                    'household' => $household, 'rows' => $queries->register($h, $this->userId(), $filters, $asOf), 'summary' => $queries->summary($h, $this->userId(), $asOf), 'asOf' => $asOf,
                ], 'register-aset', 'a4', 'landscape');
            }
            $table = $exports->register($h, $this->userId(), $filters, $asOf);

            return TabularExport::download('register-aset', $q['format'], $table['headers'], $table['rows'], $table['sheet']);
        }

        return view('assets::reports.register', ['rows' => $queries->register($h, $this->userId(), $filters, $asOf), 'summary' => $queries->summary($h, $this->userId(), $asOf), 'asOf' => $asOf, 'filters' => $filters]);
    }

    public function schedule(Request $request, ExportService $exports, Auditor $auditor): View|BinaryFileResponse
    {
        $h = $this->household('assets.view');
        $q = $request->validate(['format' => ['nullable', 'in:xlsx,csv']]);
        $table = $exports->schedule($h, $this->userId());
        if (isset($q['format'])) {
            $auditor->record('assets.export', $h, 'depreciation_schedule', null, ['format' => $q['format']], $this->userId());

            return TabularExport::download('jadwal-penyusutan', $q['format'], $table['headers'], $table['rows'], $table['sheet']);
        }

        return view('assets::reports.schedule', ['table' => $table]);
    }

    /** Jadwal penyusutan satu aset (XLSX/CSV). */
    public function assetSchedule(Request $request, string $asset, ExportService $exports, Auditor $auditor): BinaryFileResponse
    {
        $model = $this->asset('assets.view', $asset);
        $q = $request->validate(['format' => ['required', 'in:xlsx,csv']]);
        $table = $exports->schedule($model->household_id, $this->userId(), $model->id);
        $auditor->record('assets.export', $model->household_id, 'asset', $model->id, ['format' => $q['format'], 'what' => 'schedule'], $this->userId());

        return TabularExport::download('jadwal-penyusutan-'.$model->id, $q['format'], $table['headers'], $table['rows'], $table['sheet']);
    }

    public function byCategory(AssetQueries $queries, HouseholdDirectory $households): View
    {
        $h = $this->household('assets.view');
        $tz = $households->findHousehold($h)->timezone ?? 'UTC';
        $asOf = CarbonImmutable::now($tz)->format('Y-m-d');

        return view('assets::reports.by-category', ['groups' => $queries->byCategory($h, $this->userId(), $asOf), 'summary' => $queries->summary($h, $this->userId(), $asOf), 'asOf' => $asOf]);
    }
}
