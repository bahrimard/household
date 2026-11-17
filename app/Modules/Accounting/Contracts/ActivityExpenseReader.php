<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Contracts;

use App\Modules\Accounting\Data\ActivityExpense;

/** Dipakai modul Media untuk laporan aktivitas (PRD §14.2): pengeluaran yang ditautkan ke sebuah aktivitas. */
interface ActivityExpenseReader
{
    /** @return list<ActivityExpense> transaksi expense berstatus posted dengan activity_id tersebut */
    public function expensesFor(string $householdId, string $activityId): array;
}
