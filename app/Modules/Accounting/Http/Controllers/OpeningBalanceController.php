<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Application\OpeningBalanceService;
use App\Modules\Accounting\Models\Account;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class OpeningBalanceController extends FinanceController
{
    public function show(): View
    {
        $h = $this->household('finance.post');
        $this->ensureChart($h);

        return view('accounting::opening-balance', [
            'accounts' => Account::query()->where('household_id', $h)->whereIn('type', ['asset', 'liability'])->where('is_postable', true)
                ->where('is_active', true)->where('is_contra', false)->orderBy('code')->get(),
        ]);
    }

    public function store(Request $request, OpeningBalanceService $service): RedirectResponse
    {
        $h = $this->household('finance.post');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'balances' => ['required', 'array'], 'balances.*' => ['nullable', 'string', 'max:30'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);
        $posted = $service->record($h, $this->userId(), $data['date'], array_filter($data['balances'], fn ($v) => $v !== null && $v !== ''), $data['idempotency_key'] ?? null);

        return redirect()->route('finance.transactions.show', $posted->transactionId)->with('status', 'Saldo awal dicatat.');
    }
}
