<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Application\BudgetService;
use App\Modules\Accounting\Contracts\AccountDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class BudgetController extends FinanceController
{
    public function index(Request $request, BudgetService $budgets, AccountDirectory $accounts): View
    {
        $h = $this->household('finance.view');
        $q = $request->validate(['period_type' => ['nullable', 'in:monthly,yearly'], 'date' => ['nullable', 'date_format:Y-m-d']]);
        $type = $q['period_type'] ?? 'monthly';
        $date = $q['date'] ?? $this->today();

        return view('accounting::budgets.index', [
            'report' => $budgets->report($h, $type, $date), 'periodType' => $type, 'date' => $date,
            'categories' => array_values(array_filter($accounts->postableAccounts($h), fn ($a) => in_array($a->type, ['expense', 'income'], true))),
            'canManage' => $this->allows('finance.manage_accounts'),
        ]);
    }

    public function store(Request $request, BudgetService $budgets): RedirectResponse
    {
        $h = $this->household('finance.manage_accounts');
        $data = $request->validate([
            'account_id' => ['required', 'uuid'], 'period_type' => ['required', 'in:monthly,yearly'],
            'period_start' => ['required', 'date_format:Y-m-d'], 'amount' => ['required', 'string', 'max:30'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $budgets->set($h, $this->userId(), $data['account_id'], $data['period_type'], $data['period_start'], $data['amount'], $data['notes'] ?? null);

        return back()->with('status', 'Anggaran disimpan.');
    }

    public function destroy(string $budget, BudgetService $budgets): RedirectResponse
    {
        $budgets->delete($this->household('finance.manage_accounts'), $budget, $this->userId());

        return back()->with('status', 'Anggaran dihapus.');
    }
}
