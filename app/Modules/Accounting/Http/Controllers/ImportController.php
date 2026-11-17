<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Application\ImportService;
use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Domain\ImportParsing;
use App\Modules\Accounting\Models\ImportRow;
use App\Shared\Support\Spreadsheet\TabularExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Wizard impor XLSX/CSV: unggah → pemetaan → pratinjau → commit (draf) → riwayat → rollback. */
final class ImportController extends FinanceController
{
    public function index(ImportService $imports): View
    {
        $h = $this->household('finance.import');

        return view('accounting::import.index', ['batches' => $imports->history($h)]);
    }

    public function upload(Request $request, ImportService $imports): RedirectResponse
    {
        $h = $this->household('finance.import');
        $request->validate(['file' => ['required', 'file']]);
        $batch = $imports->upload($h, $this->userId(), $request->file('file'));

        return redirect()->route('finance.import.show', $batch->id)->with('status', 'Berkas dibaca. Petakan kolom lalu lihat pratinjau.');
    }

    public function show(Request $request, string $batch, ImportService $imports, AccountDirectory $accounts): View
    {
        $h = $this->household('finance.import');
        $b = $imports->find($h, $batch) ?? abort(404);
        $statusFilter = $request->query('status');

        return view('accounting::import.show', [
            'batch' => $b, 'fields' => ImportParsing::FIELDS, 'accounts' => $accounts->postableAccounts($h),
            'rows' => ImportRow::query()->where('import_batch_id', $b->id)
                ->when(in_array($statusFilter, ['valid', 'duplicate', 'error', 'imported'], true), fn ($q) => $q->where('status', $statusFilter))
                ->orderBy('row_no')->limit(200)->get(),
            'statusFilter' => $statusFilter,
        ]);
    }

    public function map(Request $request, string $batch, ImportService $imports): RedirectResponse
    {
        $h = $this->household('finance.import');
        $data = $request->validate(['mapping' => ['required', 'array'], 'mapping.*' => ['nullable', 'string', 'max:255'], 'default_account_id' => ['nullable', 'uuid']]);
        $imports->mapAndPreview($h, $batch, $data['mapping'], ['default_account_id' => $data['default_account_id'] ?? null]);

        return redirect()->route('finance.import.show', $batch)->with('status', 'Pratinjau diperbarui.');
    }

    public function commit(Request $request, string $batch, ImportService $imports): RedirectResponse
    {
        $h = $this->household('finance.import');
        $result = $imports->commit($h, $this->userId(), $batch, $request->boolean('include_duplicates'));

        return redirect()->route('finance.import.show', $batch)->with('status', "{$result->committed_rows} transaksi draf dibuat. Tinjau dan posting dari daftar transaksi.");
    }

    public function rollback(string $batch, ImportService $imports): RedirectResponse
    {
        $h = $this->household('finance.import');
        $imports->rollback($h, $this->userId(), $batch);

        return redirect()->route('finance.import.show', $batch)->with('status', 'Batch di-rollback: transaksi draf dihapus.');
    }

    public function discard(string $batch, ImportService $imports): RedirectResponse
    {
        $h = $this->household('finance.import');
        $imports->discard($h, $this->userId(), $batch);

        return redirect()->route('finance.import.index')->with('status', 'Batch dibuang.');
    }

    public function errors(string $batch, ImportService $imports): BinaryFileResponse
    {
        $h = $this->household('finance.import');
        $b = $imports->find($h, $batch) ?? abort(404);
        $rows = array_map(fn (array $r) => [$r['row_no'], $r['status'], $r['errors'], $r['raw']], $imports->errorReport($b));

        return TabularExport::download('laporan-galat-impor', 'csv', ['Baris', 'Status', 'Galat', 'Data asli'], $rows, 'Galat');
    }
}
