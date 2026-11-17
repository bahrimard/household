<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Daftar transaksi dengan filter periode/kategori/anggota/akun, pencarian, dan paginasi. Selalu dibatasi ke satu rumah tangga. */
final class TransactionFinder
{
    public const FILTERS = ['from', 'to', 'type', 'status', 'account_id', 'category_id', 'person_id', 'counterparty_id', 'q'];

    /**
     * @param  array<string, mixed>  $filters
     */
    public function query(string $householdId, array $filters): Builder
    {
        $uuid = fn (mixed $v): ?string => is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1 ? $v : null;
        $date = fn (mixed $v): ?string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false ? $v : null;

        $q = DB::table('transactions as t')
            ->leftJoin('accounts as fa', 'fa.id', '=', 't.from_account_id')
            ->leftJoin('accounts as ta', 'ta.id', '=', 't.to_account_id')
            ->leftJoin('accounts as ca', 'ca.id', '=', 't.category_account_id')
            ->where('t.household_id', $householdId);

        if (($from = $date($filters['from'] ?? null)) !== null) {
            $q->where('t.occurred_on', '>=', $from);
        }
        if (($to = $date($filters['to'] ?? null)) !== null) {
            $q->where('t.occurred_on', '<=', $to);
        }
        if (isset($filters['type']) && $filters['type'] !== '') {
            $q->where('t.type', (string) $filters['type']);
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $q->where('t.status', (string) $filters['status']);
        }
        if (($category = $uuid($filters['category_id'] ?? null)) !== null) {
            $q->where('t.category_account_id', $category);
        }
        if (($account = $uuid($filters['account_id'] ?? null)) !== null) {
            $q->where(fn ($w) => $w->where('t.from_account_id', $account)->orWhere('t.to_account_id', $account)->orWhere('t.category_account_id', $account)
                ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('transaction_lines as tl')->whereColumn('tl.transaction_id', 't.id')->where('tl.account_id', $account)));
        }
        if (($person = $uuid($filters['person_id'] ?? null)) !== null) {
            $q->where(fn ($w) => $w->where('t.person_id', $person)
                ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('transaction_lines as tl')->whereColumn('tl.transaction_id', 't.id')->where('tl.person_id', $person)));
        }
        if (($counterparty = $uuid($filters['counterparty_id'] ?? null)) !== null) {
            $q->where('t.counterparty_id', $counterparty);
        }
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search).'%';
            $q->where(fn ($w) => $w->where('t.description', 'ilike', $like)->orWhere('t.reference_no', 'ilike', $like)->orWhere('t.notes', 'ilike', $like));
        }

        return $q->orderByDesc('t.occurred_on')->orderByDesc('t.created_at')
            ->select(['t.id', 't.type', 't.status', 't.occurred_on', 't.description', 't.amount', 't.currency', 't.person_id', 't.reference_no', 't.is_advanced',
                'fa.name as from_name', 'ta.name as to_name', 'ca.name as category_name', 'fa.code as from_code', 'ta.code as to_code', 'ca.code as category_code']);
    }

    /** @param  array<string, mixed>  $filters */
    public function paginate(string $householdId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        return $this->query($householdId, $filters)->paginate($perPage)->withQueryString();
    }
}
