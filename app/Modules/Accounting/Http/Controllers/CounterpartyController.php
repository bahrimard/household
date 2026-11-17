<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Application\CounterpartyService;
use App\Modules\Accounting\Models\Counterparty;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class CounterpartyController extends FinanceController
{
    public function index(): View
    {
        $h = $this->household('finance.view');

        return view('accounting::counterparties.index', [
            'counterparties' => Counterparty::query()->where('household_id', $h)->orderByDesc('is_active')->orderBy('name')->get(),
            'types' => CounterpartyService::TYPES, 'canManage' => $this->allows('finance.manage_accounts'),
        ]);
    }

    public function store(Request $request, CounterpartyService $service): RedirectResponse
    {
        $h = $this->household('finance.manage_accounts');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'], 'type' => ['required', Rule::in(array_keys(CounterpartyService::TYPES))],
            'phone' => ['nullable', 'string', 'max:40'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $service->create($h, $this->userId(), $data);

        return back()->with('status', 'Lawan transaksi ditambahkan.');
    }

    public function toggle(Request $request, string $counterparty, CounterpartyService $service): RedirectResponse
    {
        $service->setActive($this->household('finance.manage_accounts'), $counterparty, $this->userId(), $request->boolean('active'));

        return back()->with('status', 'Status diperbarui.');
    }
}
