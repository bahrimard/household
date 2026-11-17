<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers\Api;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Accounting\Http\Controllers\FinanceController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST: /api/v1/finance/reports/... Semua angka string desimal dan dihitung dari jurnal. */
final class ReportController extends FinanceController
{
    public function balanceSheet(Request $request, ReportService $reports): JsonResponse
    {
        $h = $this->household('finance.view');
        $asOf = $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']])['as_of'] ?? $this->today();

        return response()->json(['data' => $reports->balanceSheet($h, $asOf)]);
    }

    public function incomeStatement(Request $request, ReportService $reports): JsonResponse
    {
        $h = $this->household('finance.view');
        $p = $this->period($request);

        return response()->json(['data' => $reports->incomeStatement($h, $p->from, $p->to)]);
    }

    public function cashFlow(Request $request, ReportService $reports): JsonResponse
    {
        $h = $this->household('finance.view');
        $p = $this->period($request);

        return response()->json(['data' => $reports->cashFlow($h, $p->from, $p->to)]);
    }

    public function trialBalance(Request $request, ReportService $reports): JsonResponse
    {
        $h = $this->household('finance.view');
        $asOf = $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']])['as_of'] ?? $this->today();

        return response()->json(['data' => $reports->trialBalance($h, $asOf)]);
    }

    public function dashboard(Request $request, ReportService $reports): JsonResponse
    {
        $h = $this->household('finance.view');
        $p = $this->period($request);

        return response()->json(['data' => $reports->dashboard($h, $p->from, $p->to)]);
    }
}
