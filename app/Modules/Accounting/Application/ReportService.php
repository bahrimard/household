<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Domain\AccountType;
use App\Shared\Domain\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Semua laporan DIHITUNG dari journal_lines (tanpa saldo tersimpan, ADR-0003) sehingga reproducible dan
 * dapat ditelusuri ke transaksi sumber. Saldo memakai "tanda kelompok": aset/beban = D−K; kewajiban/ekuitas/pendapatan = K−D.
 *
 * @phpstan-type TreeRow array{id: string, parent_id: ?string, code: string, name: string, type: string, depth: int, is_postable: bool, is_active: bool, is_cash: bool, is_contra: bool, has_children: bool, own: string, total: string}
 */
final class ReportService
{
    /** @return list<array{id: string, parent_id: ?string, code: string, name: string, type: string, is_postable: bool, is_active: bool, is_cash: bool, is_contra: bool, sort_order: int}> */
    public function accounts(string $householdId): array
    {
        return DB::table('accounts')->where('household_id', $householdId)->orderBy('code')
            ->get(['id', 'parent_id', 'code', 'name', 'type', 'is_postable', 'is_active', 'is_cash', 'is_contra', 'sort_order'])
            ->map(fn ($a) => [
                'id' => (string) $a->id, 'parent_id' => $a->parent_id !== null ? (string) $a->parent_id : null, 'code' => (string) $a->code,
                'name' => (string) $a->name, 'type' => (string) $a->type, 'is_postable' => (bool) $a->is_postable, 'is_active' => (bool) $a->is_active,
                'is_cash' => (bool) $a->is_cash, 'is_contra' => (bool) $a->is_contra, 'sort_order' => (int) $a->sort_order,
            ])->all();
    }

    /**
     * Jumlah debit/kredit per akun pada rentang (batas null = tak terbatas).
     *
     * @return array<string, array{debit: string, credit: string}>
     */
    public function sums(string $householdId, ?string $from = null, ?string $to = null, ?string $personId = null): array
    {
        $rows = DB::table('journal_lines')->where('household_id', $householdId)
            ->when($from !== null, fn ($q) => $q->where('entry_date', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('entry_date', '<=', $to))
            ->when($personId !== null, fn ($q) => $q->where('person_id', $personId))
            ->groupBy('account_id')
            ->selectRaw('account_id, COALESCE(SUM(debit),0) AS d, COALESCE(SUM(credit),0) AS c')->get();

        $result = [];
        foreach ($rows as $r) {
            $result[(string) $r->account_id] = ['debit' => bcadd((string) $r->d, '0', 4), 'credit' => bcadd((string) $r->c, '0', 4)];
        }

        return $result;
    }

    /**
     * Pohon akun datar (urut DFS) dengan saldo sendiri dan total (termasuk turunan). Akun bersaldo nol disembunyikan bila $onlyActive.
     *
     * @param  list<array{id: string, parent_id: ?string, code: string, name: string, type: string, is_postable: bool, is_active: bool, is_cash: bool, is_contra: bool, sort_order: int}>  $accounts
     * @param  array<string, array{debit: string, credit: string}>  $sums
     * @return list<TreeRow>
     */
    public function tree(array $accounts, array $sums, ?string $type = null, bool $hideZero = false): array
    {
        $byParent = [];
        $ids = array_column($accounts, 'id');
        foreach ($accounts as $a) {
            $parent = $a['parent_id'] !== null && in_array($a['parent_id'], $ids, true) ? $a['parent_id'] : '';
            $byParent[$parent][] = $a;
        }
        foreach ($byParent as &$children) {
            usort($children, fn ($x, $y) => [$x['code']] <=> [$y['code']]);
        }
        unset($children);

        $totals = [];
        $own = [];
        $compute = function (array $account) use (&$compute, &$totals, &$own, $byParent, $sums): string {
            $s = $sums[$account['id']] ?? ['debit' => '0', 'credit' => '0'];
            $signed = AccountType::from($account['type'])->signedBalance($s['debit'], $s['credit']);
            $own[$account['id']] = $signed;
            $total = $signed;
            foreach ($byParent[$account['id']] ?? [] as $child) {
                $total = Decimal::add($total, $compute($child));
            }

            return $totals[$account['id']] = $total;
        };
        foreach ($byParent[''] ?? [] as $root) {
            $compute($root);
        }

        $rows = [];
        $walk = function (array $account, int $depth) use (&$walk, &$rows, $byParent, $totals, $own, $hideZero, $type): void {
            if (($type !== null && $account['type'] !== $type) || ($hideZero && Decimal::isZero($totals[$account['id']]) && Decimal::isZero($own[$account['id']]))) {
                return;
            }
            $rows[] = [
                'id' => $account['id'], 'parent_id' => $account['parent_id'], 'code' => $account['code'], 'name' => $account['name'],
                'type' => $account['type'], 'depth' => $depth, 'is_postable' => $account['is_postable'], 'is_active' => $account['is_active'],
                'is_cash' => $account['is_cash'], 'is_contra' => $account['is_contra'],
                'has_children' => isset($byParent[$account['id']]), 'own' => $own[$account['id']], 'total' => $totals[$account['id']],
            ];
            foreach ($byParent[$account['id']] ?? [] as $child) {
                $walk($child, $depth + 1);
            }
        };
        foreach ($byParent[''] ?? [] as $root) {
            $walk($root, 0);
        }

        return $rows;
    }

    /** Total sebuah tipe = jumlah total node akar bertipe itu. @param  list<TreeRow>  $rows */
    private function rootTotal(array $rows): string
    {
        $sum = '0.0000';
        foreach ($rows as $row) {
            if ($row['depth'] === 0) {
                $sum = Decimal::add($sum, $row['total']);
            }
        }

        return $sum;
    }

    /**
     * Neraca per tanggal. Laba berjalan (pendapatan − beban kumulatif) ditampilkan di ekuitas agar neraca seimbang
     * tanpa jurnal penutup.
     *
     * @return array<string, mixed>
     */
    public function balanceSheet(string $householdId, string $asOf): array
    {
        $accounts = $this->accounts($householdId);
        $sums = $this->sums($householdId, null, $asOf);

        $assets = $this->tree($accounts, $sums, 'asset', true);
        $liabilities = $this->tree($accounts, $sums, 'liability', true);
        $equity = $this->tree($accounts, $sums, 'equity', true);
        $income = $this->rootTotal($this->tree($accounts, $sums, 'income'));
        $expense = $this->rootTotal($this->tree($accounts, $sums, 'expense'));

        $totalAssets = $this->rootTotal($assets);
        $totalLiabilities = $this->rootTotal($liabilities);
        $equityAccounts = $this->rootTotal($equity);
        $currentEarnings = Decimal::sub($income, $expense);
        $totalEquity = Decimal::add($equityAccounts, $currentEarnings);

        return [
            'as_of' => $asOf, 'assets' => $assets, 'liabilities' => $liabilities, 'equity' => $equity,
            'current_earnings' => $currentEarnings, 'total_assets' => $totalAssets, 'total_liabilities' => $totalLiabilities,
            'total_equity' => $totalEquity, 'net_worth' => Decimal::sub($totalAssets, $totalLiabilities),
            'balanced' => Decimal::cmp($totalAssets, Decimal::add($totalLiabilities, $totalEquity)) === 0,
        ];
    }

    /** @return array<string, mixed> */
    public function incomeStatement(string $householdId, string $from, string $to): array
    {
        $accounts = $this->accounts($householdId);
        $sums = $this->sums($householdId, $from, $to);
        $income = $this->tree($accounts, $sums, 'income', true);
        $expenses = $this->tree($accounts, $sums, 'expense', true);
        $totalIncome = $this->rootTotal($income);
        $totalExpense = $this->rootTotal($expenses);

        return [
            'from' => $from, 'to' => $to, 'income' => $income, 'expenses' => $expenses,
            'total_income' => $totalIncome, 'total_expenses' => $totalExpense, 'net' => Decimal::sub($totalIncome, $totalExpense),
        ];
    }

    /** @return array<string, mixed> */
    public function trialBalance(string $householdId, string $asOf): array
    {
        $accounts = $this->accounts($householdId);
        $sums = $this->sums($householdId, null, $asOf);
        $rows = [];
        $totalDebit = '0.0000';
        $totalCredit = '0.0000';
        foreach ($accounts as $a) {
            $s = $sums[$a['id']] ?? null;
            if ($s === null) {
                continue;
            }
            $net = Decimal::sub($s['debit'], $s['credit']);
            $debit = Decimal::cmp($net, '0') > 0 ? $net : '0.0000';
            $credit = Decimal::cmp($net, '0') < 0 ? Decimal::neg($net) : '0.0000';
            $totalDebit = Decimal::add($totalDebit, $debit);
            $totalCredit = Decimal::add($totalCredit, $credit);
            $rows[] = ['account_id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'type' => $a['type'], 'debit' => $debit, 'credit' => $credit];
        }

        return [
            'as_of' => $asOf, 'rows' => $rows, 'total_debit' => $totalDebit, 'total_credit' => $totalCredit,
            'balanced' => Decimal::cmp($totalDebit, $totalCredit) === 0,
        ];
    }

    /**
     * Buku besar sebuah akun (akun grup mencakup turunannya) beserta transaksi sumber untuk drill-down.
     *
     * @return array<string, mixed>|null null bila akun bukan milik rumah tangga
     */
    public function ledger(string $householdId, string $accountId, ?string $from = null, ?string $to = null): ?array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $accountId) !== 1) {
            return null;
        }
        $account = DB::table('accounts')->where('household_id', $householdId)->where('id', $accountId)->first();
        if ($account === null) {
            return null;
        }
        $type = AccountType::from((string) $account->type);
        $ids = $this->descendantIds($householdId, $accountId);

        $opening = '0.0000';
        if ($from !== null) {
            $o = DB::table('journal_lines')->where('household_id', $householdId)->whereIn('account_id', $ids)->where('entry_date', '<', $from)
                ->selectRaw('COALESCE(SUM(debit),0) AS d, COALESCE(SUM(credit),0) AS c')->first();
            $opening = $type->signedBalance((string) $o->d, (string) $o->c);
        }

        $lines = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.household_id', $householdId)->whereIn('l.account_id', $ids)
            ->when($from !== null, fn ($q) => $q->where('l.entry_date', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('l.entry_date', '<=', $to))
            ->orderBy('l.entry_date')->orderBy('e.created_at')->orderBy('l.line_no')
            ->get(['l.id', 'l.entry_date', 'l.journal_entry_id', 'e.transaction_id', 'e.description', 'e.reversal_of_id', 'l.memo', 'l.debit', 'l.credit', 'a.code', 'a.name']);

        $running = $opening;
        $totalDebit = '0.0000';
        $totalCredit = '0.0000';
        $rows = [];
        foreach ($lines as $l) {
            $debit = bcadd((string) $l->debit, '0', 4);
            $credit = bcadd((string) $l->credit, '0', 4);
            $running = Decimal::add($running, $type->signedBalance($debit, $credit));
            $totalDebit = Decimal::add($totalDebit, $debit);
            $totalCredit = Decimal::add($totalCredit, $credit);
            $rows[] = [
                'line_id' => (string) $l->id, 'date' => (string) $l->entry_date, 'journal_entry_id' => (string) $l->journal_entry_id,
                'transaction_id' => (string) $l->transaction_id, 'description' => (string) $l->description, 'memo' => $l->memo,
                'is_reversal' => $l->reversal_of_id !== null, 'account_code' => (string) $l->code, 'account_name' => (string) $l->name,
                'debit' => $debit, 'credit' => $credit, 'balance' => $running,
            ];
        }

        return [
            'account' => ['id' => (string) $account->id, 'code' => (string) $account->code, 'name' => (string) $account->name, 'type' => (string) $account->type],
            'from' => $from, 'to' => $to, 'opening' => $opening, 'rows' => $rows,
            'total_debit' => $totalDebit, 'total_credit' => $totalCredit, 'closing' => $running,
        ];
    }

    /**
     * Daftar baris jurnal (untuk ekspor jurnal) dengan ID transaksi dan jalur hierarki akun.
     *
     * @return list<array<string, mixed>>
     */
    public function journalRows(string $householdId, ?string $from, ?string $to): array
    {
        $paths = $this->accountPaths($householdId);
        $lines = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('transactions as t', 't.id', '=', 'e.transaction_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.household_id', $householdId)
            ->when($from !== null, fn ($q) => $q->where('l.entry_date', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('l.entry_date', '<=', $to))
            ->orderBy('l.entry_date')->orderBy('e.created_at')->orderBy('l.line_no')
            ->get(['l.entry_date', 'e.id as entry_id', 'e.transaction_id', 't.type', 't.status', 'e.description', 'e.reference', 'e.reversal_of_id', 'a.id as account_id', 'a.code', 'a.name', 'l.debit', 'l.credit', 'l.memo', 'l.person_id']);

        return $lines->map(fn ($l) => [
            'date' => (string) $l->entry_date, 'journal_entry_id' => (string) $l->entry_id, 'transaction_id' => (string) $l->transaction_id,
            'type' => (string) $l->type, 'status' => (string) $l->status, 'description' => (string) $l->description, 'reference' => $l->reference,
            'is_reversal' => $l->reversal_of_id !== null, 'account_code' => (string) $l->code, 'account_name' => (string) $l->name,
            'account_path' => $paths[(string) $l->account_id] ?? (string) $l->name, 'debit' => bcadd((string) $l->debit, '0', 4),
            'credit' => bcadd((string) $l->credit, '0', 4), 'memo' => $l->memo, 'person_id' => $l->person_id,
        ])->all();
    }

    /**
     * Arus kas dari entri yang menyentuh akun kas (is_cash). Entri yang net-nol terhadap kas (mis. transfer antar kas)
     * diabaikan. Efek kas tiap baris lawan = kredit − debit, sehingga jumlahnya selalu sama dengan perubahan kas bersih.
     *
     * @return array<string, mixed>
     */
    public function cashFlow(string $householdId, string $from, string $to): array
    {
        $cashIds = DB::table('accounts')->where('household_id', $householdId)->where('is_cash', true)->pluck('id')->map(fn ($i) => (string) $i)->all();
        $opening = '0.0000';
        $closing = '0.0000';
        if ($cashIds !== []) {
            $q = fn (string $op, string $date) => DB::table('journal_lines')->where('household_id', $householdId)->whereIn('account_id', $cashIds)->where('entry_date', $op, $date)
                ->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) AS n')->value('n');
            $opening = bcadd((string) $q('<', $from), '0', 4);
            $closing = bcadd((string) $q('<=', $to), '0', 4);
        }

        $lines = $cashIds === [] ? collect() : DB::table('journal_lines as l')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.household_id', $householdId)->whereBetween('l.entry_date', [$from, $to])
            ->whereIn('l.journal_entry_id', DB::table('journal_lines')->where('household_id', $householdId)->whereBetween('entry_date', [$from, $to])->whereIn('account_id', $cashIds)->select('journal_entry_id'))
            ->get(['l.journal_entry_id', 'l.debit', 'l.credit', 'a.id as account_id', 'a.code', 'a.name', 'a.type', 'a.is_cash']);

        $entries = [];
        foreach ($lines as $l) {
            $entries[(string) $l->journal_entry_id][] = $l;
        }

        $sections = ['operating' => [], 'investing' => [], 'financing' => []];
        $ignored = 0;
        foreach ($entries as $entryLines) {
            $cashNet = '0.0000';
            foreach ($entryLines as $l) {
                if ($l->is_cash) {
                    $cashNet = Decimal::add($cashNet, Decimal::sub((string) $l->debit, (string) $l->credit));
                }
            }
            if (Decimal::isZero($cashNet)) {
                $ignored++;

                continue;
            }
            foreach ($entryLines as $l) {
                if ($l->is_cash) {
                    continue;
                }
                $section = match ($l->type) {
                    'income', 'expense' => 'operating',
                    'asset' => 'investing',
                    default => 'financing',
                };
                $key = (string) $l->account_id;
                $effect = Decimal::sub((string) $l->credit, (string) $l->debit);
                $sections[$section][$key] ??= ['account_id' => $key, 'code' => (string) $l->code, 'name' => (string) $l->name, 'amount' => '0.0000'];
                $sections[$section][$key]['amount'] = Decimal::add($sections[$section][$key]['amount'], $effect);
            }
        }

        $result = [];
        $inflow = '0.0000';
        $outflow = '0.0000';
        foreach ($sections as $name => $items) {
            $items = array_values(array_filter($items, fn ($i) => ! Decimal::isZero($i['amount'])));
            usort($items, fn ($a, $b) => $a['code'] <=> $b['code']);
            $total = '0.0000';
            foreach ($items as $i) {
                $total = Decimal::add($total, $i['amount']);
                if (Decimal::cmp($i['amount'], '0') > 0) {
                    $inflow = Decimal::add($inflow, $i['amount']);
                } else {
                    $outflow = Decimal::add($outflow, Decimal::neg($i['amount']));
                }
            }
            $result[$name] = ['items' => $items, 'total' => $total];
        }
        $net = Decimal::sub($inflow, $outflow);

        return [
            'from' => $from, 'to' => $to, 'opening' => $opening, 'closing' => $closing, 'sections' => $result,
            'inflow' => $inflow, 'outflow' => $outflow, 'net' => $net, 'ignored_entries' => $ignored,
            'reconciles' => Decimal::cmp(Decimal::add($opening, $net), $closing) === 0,
        ];
    }

    /**
     * Ringkasan dasbor keuangan (PRD §6.6) untuk rentang $from..$to.
     *
     * @return array<string, mixed>
     */
    public function dashboard(string $householdId, string $from, string $to, int $trendMonths = 6): array
    {
        $statement = $this->incomeStatement($householdId, $from, $to);
        $cash = $this->cashFlow($householdId, $from, $to);
        $accounts = $this->accounts($householdId);
        $asOf = $this->sums($householdId, null, $to);
        $assets = $this->rootTotal($this->tree($accounts, $asOf, 'asset'));
        $liabilities = $this->rootTotal($this->tree($accounts, $asOf, 'liability'));

        $income = $statement['total_income'];
        $expenses = $statement['total_expenses'];
        $savings = Decimal::sub($income, $expenses);
        $savingsRate = Decimal::isZero($income) ? '0.0000' : Decimal::mul(Decimal::div($savings, $income, 6), '100', 2);

        $cashBalances = [];
        foreach ($accounts as $a) {
            if ($a['is_cash'] && isset($asOf[$a['id']])) {
                $cashBalances[] = ['account_id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'balance' => AccountType::Asset->signedBalance($asOf[$a['id']]['debit'], $asOf[$a['id']]['credit'])];
            }
        }

        return [
            'from' => $from, 'to' => $to,
            'total_income' => $income, 'total_expenses' => $expenses, 'net_cash_flow' => $cash['net'],
            'total_assets' => $assets, 'total_liabilities' => $liabilities, 'net_worth' => Decimal::sub($assets, $liabilities),
            'monthly_savings' => $savings, 'savings_rate' => $savingsRate,
            'expense_distribution' => $this->distribution($statement['expenses'], $expenses),
            'income_distribution' => $this->distribution($statement['income'], $income),
            'cash_balances' => $cashBalances,
            'trend' => $this->trend($householdId, $to, $trendMonths),
        ];
    }

    /**
     * Distribusi per akun daun (akun postable) beserta persentase.
     *
     * @param  list<TreeRow>  $rows
     * @return list<array{account_id: string, code: string, name: string, amount: string, percent: string}>
     */
    private function distribution(array $rows, string $total): array
    {
        $items = [];
        foreach ($rows as $r) {
            if ($r['is_postable'] && ! Decimal::isZero($r['own'])) {
                $items[] = [
                    'account_id' => $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'amount' => $r['own'],
                    'percent' => Decimal::isZero($total) ? '0.00' : Decimal::mul(Decimal::div($r['own'], $total, 6), '100', 2),
                ];
            }
        }
        usort($items, fn ($a, $b) => Decimal::cmp($b['amount'], $a['amount']));

        return $items;
    }

    /**
     * Tren per bulan: total aset, kewajiban, net worth akhir bulan, serta pendapatan/beban/tabungan bulan itu.
     *
     * @return list<array{month: string, assets: string, liabilities: string, net_worth: string, income: string, expenses: string, savings: string}>
     */
    public function trend(string $householdId, string $to, int $months = 6): array
    {
        $rows = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.household_id', $householdId)->where('l.entry_date', '<=', $to)
            ->groupByRaw("to_char(l.entry_date, 'YYYY-MM'), a.type")
            ->orderByRaw("to_char(l.entry_date, 'YYYY-MM')")
            ->selectRaw("to_char(l.entry_date, 'YYYY-MM') AS m, a.type AS t, SUM(l.debit) AS d, SUM(l.credit) AS c")->get();

        $perMonth = [];
        foreach ($rows as $r) {
            $perMonth[(string) $r->m][(string) $r->t] = [(string) $r->d, (string) $r->c];
        }

        $end = new \DateTimeImmutable($to);
        $series = [];
        $cumulative = ['asset' => '0.0000', 'liability' => '0.0000'];
        $keys = array_keys($perMonth);
        sort($keys);
        $startKey = $end->modify('first day of this month')->modify('-'.($months - 1).' months')->format('Y-m');
        $firstKey = $keys[0] ?? $startKey;
        $cursor = new \DateTimeImmutable(min($firstKey, $startKey).'-01');
        $last = $end->format('Y-m');
        while ($cursor->format('Y-m') <= $last) {
            $m = $cursor->format('Y-m');
            $data = $perMonth[$m] ?? [];
            foreach (['asset' => AccountType::Asset, 'liability' => AccountType::Liability] as $key => $type) {
                $d = $data[$key] ?? ['0', '0'];
                $cumulative[$key] = Decimal::add($cumulative[$key], $type->signedBalance($d[0], $d[1]));
            }
            $income = isset($data['income']) ? AccountType::Income->signedBalance($data['income'][0], $data['income'][1]) : '0.0000';
            $expense = isset($data['expense']) ? AccountType::Expense->signedBalance($data['expense'][0], $data['expense'][1]) : '0.0000';
            if ($m >= $startKey) {
                $series[] = [
                    'month' => $m, 'assets' => $cumulative['asset'], 'liabilities' => $cumulative['liability'],
                    'net_worth' => Decimal::sub($cumulative['asset'], $cumulative['liability']),
                    'income' => $income, 'expenses' => $expense, 'savings' => Decimal::sub($income, $expense),
                ];
            }
            $cursor = $cursor->modify('+1 month');
        }

        return $series;
    }

    /**
     * Alokasi anggota: pendapatan/beban per person (dari person_id pada baris jurnal).
     *
     * @return list<array{person_id: ?string, income: string, expenses: string}>
     */
    public function memberAllocation(string $householdId, string $from, string $to): array
    {
        $rows = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.household_id', $householdId)->whereBetween('l.entry_date', [$from, $to])->whereIn('a.type', ['income', 'expense'])
            ->groupBy('l.person_id', 'a.type')->selectRaw('l.person_id AS p, a.type AS t, SUM(l.debit) AS d, SUM(l.credit) AS c')->get();
        $result = [];
        foreach ($rows as $r) {
            $key = $r->p !== null ? (string) $r->p : '';
            $result[$key] ??= ['person_id' => $r->p !== null ? (string) $r->p : null, 'income' => '0.0000', 'expenses' => '0.0000'];
            $type = AccountType::from((string) $r->t);
            $field = $type === AccountType::Income ? 'income' : 'expenses';
            $result[$key][$field] = Decimal::add($result[$key][$field], $type->signedBalance((string) $r->d, (string) $r->c));
        }

        return array_values($result);
    }

    /** @return list<string> id akun beserta semua turunannya */
    public function descendantIds(string $householdId, string $accountId): array
    {
        $map = DB::table('accounts')->where('household_id', $householdId)->pluck('parent_id', 'id')->all();
        $ids = [$accountId];
        $frontier = [$accountId];
        while ($frontier !== []) {
            $next = [];
            foreach ($map as $id => $parent) {
                if ($parent !== null && in_array($parent, $frontier, true) && ! in_array((string) $id, $ids, true)) {
                    $ids[] = (string) $id;
                    $next[] = (string) $id;
                }
            }
            $frontier = $next;
        }

        return $ids;
    }

    /** @return array<string, string> id → "1000 Aset > 1200 Rekening Bank > ..." */
    public function accountPaths(string $householdId): array
    {
        $accounts = [];
        foreach ($this->accounts($householdId) as $a) {
            $accounts[$a['id']] = $a;
        }
        $paths = [];
        foreach ($accounts as $id => $a) {
            $parts = [];
            $cursor = $a;
            $guard = 0;
            while ($cursor !== null && $guard++ < 20) {
                array_unshift($parts, $cursor['code'].' '.$cursor['name']);
                $cursor = $cursor['parent_id'] !== null ? ($accounts[$cursor['parent_id']] ?? null) : null;
            }
            $paths[$id] = implode(' > ', $parts);
        }

        return $paths;
    }
}
