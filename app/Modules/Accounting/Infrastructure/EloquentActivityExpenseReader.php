<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Infrastructure;

use App\Modules\Accounting\Contracts\ActivityExpenseReader;
use App\Modules\Accounting\Data\ActivityExpense;
use Illuminate\Support\Facades\DB;

final class EloquentActivityExpenseReader implements ActivityExpenseReader
{
    public function expensesFor(string $householdId, string $activityId): array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $activityId) !== 1) {
            return [];
        }

        return DB::table('transactions as t')
            ->leftJoin('accounts as a', 'a.id', '=', 't.category_account_id')
            ->where('t.household_id', $householdId)
            ->where('t.activity_id', $activityId)
            ->where('t.type', 'expense')
            ->where('t.status', 'posted')
            ->orderBy('t.occurred_on')->orderBy('t.created_at')
            ->get(['t.id', 't.occurred_on', 't.description', 't.amount', 't.currency', 'a.name as account_name'])
            ->map(fn ($r) => new ActivityExpense(
                (string) $r->id, (string) $r->occurred_on, (string) $r->description, (string) $r->amount, trim((string) $r->currency),
                $r->account_name !== null ? (string) $r->account_name : null,
            ))->values()->all();
    }
}
