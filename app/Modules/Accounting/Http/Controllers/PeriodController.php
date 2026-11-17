<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Application\PeriodService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PeriodController extends FinanceController
{
    public function index(PeriodService $periods): View
    {
        $h = $this->household('finance.view');

        return view('accounting::periods.index', ['periods' => $periods->list($h), 'canClose' => $this->allows('finance.close_period')]);
    }

    public function store(Request $request, PeriodService $periods): RedirectResponse
    {
        $h = $this->household('finance.close_period');
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:60'], 'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
        $periods->create($h, $this->userId(), (string) ($data['name'] ?? ''), $data['start_date'], $data['end_date']);

        return back()->with('status', 'Periode dibuat.');
    }

    public function close(string $period, PeriodService $periods): RedirectResponse
    {
        $periods->close($this->household('finance.close_period'), $period, $this->userId());

        return back()->with('status', 'Periode ditutup: posting pada periode ini ditolak.');
    }

    public function reopen(string $period, PeriodService $periods): RedirectResponse
    {
        $periods->reopen($this->household('finance.close_period'), $period, $this->userId());

        return back()->with('status', 'Periode dibuka kembali.');
    }

    public function lock(string $period, PeriodService $periods): RedirectResponse
    {
        $periods->lock($this->household('finance.close_period'), $period, $this->userId());

        return back()->with('status', 'Periode dikunci permanen.');
    }
}
