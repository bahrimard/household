<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http;

use App\Modules\Accounting\Models\Transaction;
use App\Modules\Accounting\Models\TransactionLine;
use Illuminate\Support\Facades\DB;

/** Bentuk JSON transaksi untuk API dan respons offline-sync. */
final class TransactionPresenter
{
    /** @return array<string, mixed> */
    public static function make(Transaction $t, bool $withDetail = false): array
    {
        $data = [
            'id' => $t->id, 'type' => $t->type, 'status' => $t->status, 'occurred_on' => $t->occurred_on->format('Y-m-d'),
            'description' => $t->description, 'amount' => bcadd((string) $t->amount, '0', 4), 'currency' => trim($t->currency),
            'from_account_id' => $t->from_account_id, 'to_account_id' => $t->to_account_id, 'category_account_id' => $t->category_account_id,
            'person_id' => $t->person_id, 'counterparty_id' => $t->counterparty_id, 'payment_method' => $t->payment_method,
            'reference_no' => $t->reference_no, 'is_advanced' => $t->is_advanced, 'approved_by' => $t->approved_by,
            'import_batch_id' => $t->import_batch_id, 'asset_id' => $t->asset_id, 'activity_id' => $t->activity_id,
            'created_at' => $t->created_at?->toIso8601String(),
        ];
        if ($withDetail) {
            $data['notes'] = $t->notes;
            $data['void_reason'] = $t->void_reason;
            $data['reversal_journal_entry_id'] = $t->reversal_journal_entry_id;
            $data['lines'] = $t->is_advanced
                ? TransactionLine::query()->where('transaction_id', $t->id)->orderBy('position')->get()
                    ->map(fn (TransactionLine $l) => ['account_id' => $l->account_id, 'debit' => bcadd((string) $l->debit, '0', 4), 'credit' => bcadd((string) $l->credit, '0', 4), 'memo' => $l->memo, 'person_id' => $l->person_id])->all()
                : [];
            $data['journal'] = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('e.transaction_id', $t->id)->orderBy('e.created_at')->orderBy('l.line_no')
                ->get(['e.id as journal_entry_id', 'l.account_id', 'l.debit', 'l.credit', 'e.reversal_of_id'])
                ->map(fn ($r) => ['journal_entry_id' => $r->journal_entry_id, 'account_id' => $r->account_id, 'debit' => bcadd((string) $r->debit, '0', 4), 'credit' => bcadd((string) $r->credit, '0', 4), 'is_reversal' => $r->reversal_of_id !== null])->all();
        }

        return $data;
    }
}
