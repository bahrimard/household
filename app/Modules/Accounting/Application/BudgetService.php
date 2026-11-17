<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Domain\Amount;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Budget;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;

/** Anggaran vs realisasi. Realisasi dihitung dari jurnal (akun grup = jumlah turunannya). */
final class BudgetService
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly Auditor $auditor,
    ) {}

    public function set(string $householdId, string $userId, string $accountId, string $periodType, string $periodStart, string $amount, ?string $notes = null): Budget
    {
        if (! in_array($periodType, ['monthly', 'yearly'], true)) {
            throw new DomainRuleViolation('Jenis periode anggaran tidak valid.', 'period_type');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodStart);
        if ($date === false || $date->format('Y-m-d') !== $periodStart) {
            throw new DomainRuleViolation('Tanggal awal periode tidak valid.', 'period_start');
        }
        $start = $periodType === 'monthly' ? $date->format('Y-m-01') : $date->format('Y-01-01');
        $account = Account::query()->where('household_id', $householdId)->whereKey($accountId)->first();
        if ($account === null || ! in_array($account->type, ['expense', 'income'], true)) {
            throw new DomainRuleViolation('Anggaran hanya untuk akun beban atau pendapatan milik rumah tangga ini.', 'account_id');
        }
        $value = Amount::parse($amount, 'amount');

        $budget = Budget::query()->updateOrCreate(
            ['household_id' => $householdId, 'account_id' => $account->id, 'period_type' => $periodType, 'period_start' => $start],
            ['amount' => $value, 'notes' => $notes, 'created_by' => $userId],
        );
        $this->auditor->record('finance.budget.set', $householdId, 'budget', $budget->id, ['account_id' => $account->id, 'amount' => $value], $userId);

        return $budget;
    }

    public function delete(string $householdId, string $budgetId, string $userId): void
    {
        $budget = Budget::query()->where('household_id', $householdId)->whereKey($budgetId)->first() ?? throw new DomainRuleViolation('Anggaran tidak ditemukan.');
        $budget->delete();
        $this->auditor->record('finance.budget.deleted', $householdId, 'budget', $budgetId, [], $userId);
    }

    /**
     * @return array{period_type: string, from: string, to: string, rows: list<array<string, mixed>>, total_budget: string, total_actual: string}
     */
    public function report(string $householdId, string $periodType, string $anchor): array
    {
        $date = new \DateTimeImmutable($anchor);
        [$from, $to] = $periodType === 'yearly'
            ? [$date->format('Y-01-01'), $date->format('Y-12-31')]
            : [$date->format('Y-m-01'), $date->modify('last day of this month')->format('Y-m-d')];
        $periodType = $periodType === 'yearly' ? 'yearly' : 'monthly';

        $accounts = $this->reports->accounts($householdId);
        $tree = [];
        foreach ($this->reports->tree($accounts, $this->reports->sums($householdId, $from, $to)) as $row) {
            $tree[$row['id']] = $row;
        }

        $rows = [];
        $totalBudget = '0';
        $totalActual = '0';
        $budgets = Budget::query()->where('household_id', $householdId)->where('period_type', $periodType)->where('period_start', $from)->get();
        foreach ($budgets as $b) {
            $account = $tree[$b->account_id] ?? null;
            if ($account === null) {
                continue;
            }
            $actual = $account['total'];
            $budgeted = Decimal::normalize($b->amount);
            $percent = Decimal::isZero($budgeted) ? '0.00' : Decimal::mul(Decimal::div($actual, $budgeted, 6), '100', 2);
            $isIncome = $account['type'] === 'income';
            $remaining = $isIncome ? Decimal::sub($actual, $budgeted) : Decimal::sub($budgeted, $actual);
            $rows[] = [
                'budget_id' => $b->id, 'account_id' => $b->account_id, 'code' => $account['code'], 'name' => $account['name'], 'type' => $account['type'],
                'budget' => $budgeted, 'actual' => $actual, 'remaining' => $remaining, 'percent' => $percent,
                'status' => $isIncome ? 'income' : (Decimal::cmp($actual, $budgeted) > 0 ? 'over' : (Decimal::cmp($percent, '80') >= 0 ? 'warning' : 'ok')),
            ];
            if (! $isIncome) {
                $totalBudget = Decimal::add($totalBudget, $budgeted);
                $totalActual = Decimal::add($totalActual, $actual);
            }
        }
        usort($rows, fn ($a, $b) => $a['code'] <=> $b['code']);

        return ['period_type' => $periodType, 'from' => $from, 'to' => $to, 'rows' => $rows, 'total_budget' => $totalBudget, 'total_actual' => $totalActual];
    }
}
