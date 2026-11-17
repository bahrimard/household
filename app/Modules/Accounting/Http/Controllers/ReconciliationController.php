<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Application\ReconciliationService;
use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Reconciliation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class ReconciliationController extends FinanceController
{
    public function index(): View
    {
        $h = $this->household('finance.view');

        return view('accounting::reconciliations.index', [
            'reconciliations' => Reconciliation::query()->where('household_id', $h)->orderByDesc('statement_date')->orderByDesc('created_at')->limit(100)->get(),
            'accountNames' => Account::query()->where('household_id', $h)->pluck('name', 'id')->all(),
            'cashAccounts' => collect(app(AccountDirectory::class)->postableAccounts($h, 'asset'))->filter(fn ($a) => $a->isCash)->values()->all(),
            'canReconcile' => $this->allows('finance.post'),
        ]);
    }

    public function store(Request $request, ReconciliationService $service): RedirectResponse
    {
        $h = $this->household('finance.post');
        $data = $request->validate([
            'account_id' => ['required', 'uuid'], 'statement_date' => ['required', 'date_format:Y-m-d'],
            'statement_balance' => ['required', 'string', 'max:30'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $rec = $service->start($h, $this->userId(), $data['account_id'], $data['statement_date'], $data['statement_balance'], $data['notes'] ?? null);

        return redirect()->route('finance.reconciliations.show', $rec->id);
    }

    public function show(string $reconciliation, ReconciliationService $service): View
    {
        $h = $this->household('finance.view');
        $rec = $service->find($h, $reconciliation) ?? abort(404);

        return view('accounting::reconciliations.show', [
            'rec' => $rec, 'account' => Account::query()->find($rec->account_id),
            'candidates' => $service->candidates($rec), 'summary' => $service->summary($rec), 'canReconcile' => $this->allows('finance.post'),
        ]);
    }

    public function toggle(Request $request, string $reconciliation, ReconciliationService $service): RedirectResponse
    {
        $h = $this->household('finance.post');
        $data = $request->validate(['journal_line_id' => ['required', 'uuid'], 'cleared' => ['required', 'boolean']]);
        $service->setCleared($h, $reconciliation, $data['journal_line_id'], (bool) $data['cleared'], $this->userId());

        return back();
    }

    public function complete(string $reconciliation, ReconciliationService $service): RedirectResponse
    {
        $h = $this->household('finance.post');
        $service->complete($h, $reconciliation, $this->userId());

        return back()->with('status', 'Rekonsiliasi selesai.');
    }

    public function cancel(string $reconciliation, ReconciliationService $service): RedirectResponse
    {
        $h = $this->household('finance.post');
        $service->cancel($h, $reconciliation, $this->userId());

        return redirect()->route('finance.reconciliations.index')->with('status', 'Rekonsiliasi dibatalkan.');
    }
}
