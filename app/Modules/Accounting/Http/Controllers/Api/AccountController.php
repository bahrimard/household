<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers\Api;

use App\Modules\Accounting\Application\AccountService;
use App\Modules\Accounting\Application\ReportService;
use App\Modules\Accounting\Http\Controllers\FinanceController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST: /api/v1/finance/accounts (read-only; pengelolaan COA lewat web). */
final class AccountController extends FinanceController
{
    public function index(Request $request, ReportService $reports): JsonResponse
    {
        $h = $this->household('finance.view');
        $this->ensureChart($h);
        $asOf = $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']])['as_of'] ?? $this->today();
        $withBalance = $request->boolean('with_balance');
        $accounts = $reports->accounts($h);
        $balances = $withBalance ? collect($reports->tree($accounts, $reports->sums($h, null, $asOf)))->keyBy('id') : collect();

        return response()->json(['data' => array_map(fn (array $a) => [
            'id' => $a['id'], 'parent_id' => $a['parent_id'], 'code' => $a['code'], 'name' => $a['name'], 'type' => $a['type'],
            'is_postable' => $a['is_postable'], 'is_cash' => $a['is_cash'], 'is_contra' => $a['is_contra'], 'is_active' => $a['is_active'],
        ] + ($withBalance ? ['balance' => $balances[$a['id']]['total'] ?? '0.0000'] : []), $accounts)]);
    }

    public function show(string $account, AccountService $service): JsonResponse
    {
        $h = $this->household('finance.view');
        $a = $service->find($h, $account) ?? abort(404);

        return response()->json(['data' => [
            'id' => $a->id, 'parent_id' => $a->parent_id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type, 'currency' => trim($a->currency),
            'is_postable' => $a->is_postable, 'is_cash' => $a->is_cash, 'is_contra' => $a->is_contra, 'is_active' => $a->is_active, 'version' => $a->version,
        ]]);
    }
}
