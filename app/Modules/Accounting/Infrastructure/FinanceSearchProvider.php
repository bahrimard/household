<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Infrastructure;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\SearchResult;
use App\Shared\Support\Format;
use Illuminate\Support\Facades\DB;

/** Pencarian global: transaksi, akun, dan lawan transaksi (hanya rumah tangga aktif dan bila berizin finance.view). */
final class FinanceSearchProvider implements SearchProvider
{
    public function __construct(private readonly Authorizer $authorizer) {}

    public function search(string $userId, string $householdId, string $query, int $limit = 10): array
    {
        $query = trim($query);
        if ($query === '' || ! $this->authorizer->allows($userId, 'finance.view', ResourceContext::household($householdId))) {
            return [];
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $query).'%';
        $results = [];

        $transactions = DB::table('transactions')->where('household_id', $householdId)
            ->where(fn ($q) => $q->where('description', 'ilike', $like)->orWhere('reference_no', 'ilike', $like))
            ->orderByDesc('occurred_on')->limit($limit)->get(['id', 'description', 'occurred_on', 'amount', 'currency', 'status']);
        foreach ($transactions as $t) {
            $results[] = new SearchResult('Transaksi', (string) $t->description, Format::date((string) $t->occurred_on).' · '.Format::money((string) $t->amount, trim((string) $t->currency)).' · '.$t->status, route('finance.transactions.show', $t->id));
        }

        $accounts = DB::table('accounts')->where('household_id', $householdId)
            ->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('code', 'ilike', $like))->orderBy('code')->limit($limit)->get(['id', 'code', 'name', 'type']);
        foreach ($accounts as $a) {
            $results[] = new SearchResult('Akun', $a->code.' '.$a->name, (string) $a->type, route('finance.accounts.show', $a->id));
        }

        $counterparties = DB::table('counterparties')->where('household_id', $householdId)->where('name', 'ilike', $like)->orderBy('name')->limit($limit)->get(['name', 'type']);
        foreach ($counterparties as $c) {
            $results[] = new SearchResult('Lawan transaksi', (string) $c->name, (string) $c->type, route('finance.counterparties.index'));
        }

        return array_slice($results, 0, $limit);
    }
}
