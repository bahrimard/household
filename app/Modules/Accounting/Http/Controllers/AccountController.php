<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Application\AccountService;
use App\Modules\Accounting\Application\ChartImporter;
use App\Modules\Accounting\Application\ExportService;
use App\Modules\Accounting\Application\ReportService;
use App\Modules\Accounting\Domain\AccountType;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Support\Spreadsheet\TabularExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Pohon COA: lihat, drill-down ke buku besar, dan kelola metadata akun. Data posted tidak pernah dimanipulasi di sini. */
final class AccountController extends FinanceController
{
    public function index(Request $request, ReportService $reports): View
    {
        $h = $this->household('finance.view');
        $this->ensureChart($h);
        $asOf = $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']])['as_of'] ?? $this->today();
        $rows = $reports->tree($reports->accounts($h), $reports->sums($h, null, $asOf));

        return view('accounting::accounts.index', [
            'rows' => $rows, 'asOf' => $asOf, 'canManage' => $this->allows('finance.manage_accounts'), 'types' => AccountType::cases(),
            'canExport' => $this->allows('finance.export'),
        ]);
    }

    public function show(Request $request, string $account, ReportService $reports): View
    {
        $h = $this->household('finance.view');
        $range = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $ledger = $reports->ledger($h, $this->uuidOrAbort($account), $range['from'] ?? null, $range['to'] ?? null) ?? abort(404);

        return view('accounting::accounts.show', ['ledger' => $ledger, 'from' => $range['from'] ?? '', 'to' => $range['to'] ?? '', 'canExport' => $this->allows('finance.export')]);
    }

    public function store(Request $request, AccountService $service): RedirectResponse|JsonResponse
    {
        $h = $this->household('finance.manage_accounts');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20'], 'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(AccountType::values())], 'parent_id' => ['nullable', 'uuid'],
            'is_postable' => ['sometimes', 'boolean'], 'is_cash' => ['sometimes', 'boolean'], 'is_contra' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $data['is_postable'] = $request->boolean('is_postable', true);
        $data['is_cash'] = $request->boolean('is_cash');
        $data['is_contra'] = $request->boolean('is_contra');
        $account = $service->create($h, $this->userId(), $data);

        return $request->expectsJson()
            ? response()->json(['data' => ['id' => $account->id, 'code' => $account->code, 'name' => $account->name]], 201)
            : redirect()->route('finance.accounts.index')->with('status', 'Akun ditambahkan.');
    }

    /** Edit inline metadata (nama, deskripsi, urutan, induk, kode/flag bila akun masih kosong). */
    public function update(Request $request, string $account, AccountService $service): RedirectResponse|JsonResponse
    {
        $h = $this->household('finance.manage_accounts');
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:20'], 'name' => ['sometimes', 'string', 'max:150'], 'type' => ['sometimes', Rule::in(AccountType::values())],
            'parent_id' => ['sometimes', 'nullable', 'uuid'], 'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'is_postable' => ['sometimes', 'boolean'], 'is_cash' => ['sometimes', 'boolean'], 'is_contra' => ['sometimes', 'boolean'],
        ]);
        // Form inline mengirim kolom kosong untuk "tidak diubah".
        foreach (['description', 'sort_order'] as $optional) {
            if (array_key_exists($optional, $data) && $data[$optional] === null && ! $request->expectsJson()) {
                unset($data[$optional]);
            }
        }
        $updated = $service->update($h, $account, $this->userId(), $data);

        return $request->expectsJson()
            ? response()->json(['data' => ['id' => $updated->id, 'name' => $updated->name, 'version' => $updated->version]])
            : back()->with('status', 'Akun diperbarui.');
    }

    public function toggle(Request $request, string $account, AccountService $service): RedirectResponse
    {
        $h = $this->household('finance.manage_accounts');
        $active = $request->boolean('active');
        $service->setActive($h, $account, $this->userId(), $active);

        return back()->with('status', $active ? 'Akun diaktifkan.' : 'Akun dinonaktifkan.');
    }

    public function destroy(string $account, AccountService $service): RedirectResponse
    {
        $h = $this->household('finance.manage_accounts');
        $service->delete($h, $account, $this->userId());

        return redirect()->route('finance.accounts.index')->with('status', 'Akun dihapus.');
    }

    public function export(Request $request, ExportService $exports, Auditor $auditor): BinaryFileResponse
    {
        $h = $this->household('finance.export');
        $format = $request->validate(['format' => ['required', 'in:xlsx,csv']])['format'];
        $table = $exports->chart($h);
        $auditor->record('finance.export', $h, 'chart_of_accounts', null, ['format' => $format], $this->userId());

        return TabularExport::download('bagan-akun', $format, $table['headers'], $table['rows'], $table['sheet']);
    }

    public function import(Request $request, ChartImporter $importer): RedirectResponse
    {
        $h = $this->household('finance.manage_accounts');
        $request->validate(['file' => ['required', 'file']]);
        $result = $importer->import($h, $this->userId(), $request->file('file'));

        $redirect = redirect()->route('finance.accounts.index')->with('status', "Impor bagan akun: {$result['created']} dibuat, {$result['skipped']} dilewati.");

        return $result['errors'] === [] ? $redirect : $redirect->withErrors(['import' => implode(' ', array_slice($result['errors'], 0, 10))]);
    }

    private function uuidOrAbort(string $id): string
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1 ? $id : abort(404);
    }
}
