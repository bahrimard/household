<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Access\Data\ResourceContext;
use App\Modules\Accounting\Application\RecurringService;
use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\RecurringTransaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class RecurringController extends FinanceController
{
    public function index(): View
    {
        $h = $this->household('finance.view');

        return view('accounting::recurring.index', [
            'items' => RecurringTransaction::query()->where('household_id', $h)->orderByDesc('is_active')->orderBy('next_run_on')->get(),
            'accounts' => app(AccountDirectory::class)->postableAccounts($h),
            'accountNames' => Account::query()->where('household_id', $h)->pluck('name', 'id')->all(),
            'canRecord' => $this->allows('finance.record'),
        ]);
    }

    public function store(Request $request, RecurringService $service): RedirectResponse
    {
        $h = $this->household('finance.record');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'], 'type' => ['required', 'in:income,expense,transfer'],
            'amount' => ['required', 'string', 'max:30'], 'description' => ['nullable', 'string', 'max:500'],
            'from_account_id' => ['nullable', 'uuid'], 'to_account_id' => ['nullable', 'uuid'], 'category_account_id' => ['nullable', 'uuid'],
            'frequency' => ['required', 'in:daily,weekly,monthly,yearly'], 'interval_n' => ['nullable', 'integer', 'min:1', 'max:366'],
            'start_date' => ['required', 'date_format:Y-m-d'], 'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'auto_post' => ['sometimes', 'boolean'],
        ]);
        $data['auto_post'] = $request->boolean('auto_post');
        if ($data['auto_post']) {
            $this->authorizeFor('finance.post', ResourceContext::household($h));
        }
        $service->create($h, $this->userId(), $data);

        return back()->with('status', 'Transaksi berulang dibuat.');
    }

    public function toggle(Request $request, string $recurring, RecurringService $service): RedirectResponse
    {
        $h = $this->household('finance.record');
        $service->setActive($h, $recurring, $this->userId(), $request->boolean('active'));

        return back()->with('status', 'Status transaksi berulang diperbarui.');
    }

    public function destroy(string $recurring, RecurringService $service): RedirectResponse
    {
        $service->delete($this->household('finance.record'), $recurring, $this->userId());

        return back()->with('status', 'Transaksi berulang dihapus.');
    }
}
