<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Domain\Amount;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Reconciliation;
use App\Modules\Accounting\Models\ReconciliationItem;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rekonsiliasi kas/bank. Jurnal immutable, sehingga penandaan "cleared" disimpan di reconciliation_items.
 * Selisih = saldo rekening koran − (saldo baris yang sudah cleared pada rekonsiliasi selesai + yang ditandai sekarang).
 */
final class ReconciliationService
{
    public function __construct(private readonly Auditor $auditor) {}

    public function start(string $householdId, string $userId, string $accountId, string $statementDate, string $statementBalance, ?string $notes = null): Reconciliation
    {
        $account = Account::query()->where('household_id', $householdId)->whereKey($accountId)->first();
        if ($account === null || ! $account->is_cash || ! $account->is_postable) {
            throw new DomainRuleViolation('Rekonsiliasi hanya untuk akun kas/bank yang dapat diposting.', 'account_id');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $statementDate);
        if ($date === false || $date->format('Y-m-d') !== $statementDate) {
            throw new DomainRuleViolation('Tanggal rekening koran tidak valid.', 'statement_date');
        }
        // Saldo rekening koran boleh negatif (mis. overdraft).
        $negative = str_starts_with(trim($statementBalance), '-');
        $balance = Amount::parse(ltrim(trim($statementBalance), '-'), 'statement_balance');
        if ($negative && ! Decimal::isZero($balance)) {
            $balance = Decimal::neg($balance);
        }

        return DB::transaction(function () use ($householdId, $userId, $account, $statementDate, $balance, $notes) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['recon:'.$account->id]);
            if (Reconciliation::query()->where('account_id', $account->id)->where('status', 'open')->exists()) {
                throw new DomainRuleViolation('Masih ada rekonsiliasi terbuka untuk akun ini; selesaikan atau batalkan dahulu.');
            }
            $rec = Reconciliation::query()->create([
                'household_id' => $householdId, 'account_id' => $account->id, 'statement_date' => $statementDate,
                'statement_balance' => $balance, 'status' => 'open', 'notes' => $notes, 'created_by' => $userId,
            ]);
            $this->auditor->record('finance.reconciliation.started', $householdId, 'reconciliation', $rec->id, ['account_id' => $account->id], $userId);

            return $rec;
        });
    }

    public function find(string $householdId, string $id): ?Reconciliation
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            return null;
        }

        return Reconciliation::query()->where('household_id', $householdId)->whereKey($id)->first();
    }

    /**
     * Baris jurnal akun hingga tanggal rekening koran yang belum di-clear pada rekonsiliasi lain.
     *
     * @return list<array{line_id: string, date: string, description: string, transaction_id: string, debit: string, credit: string, cleared: bool}>
     */
    public function candidates(Reconciliation $rec): array
    {
        $rows = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->leftJoin('reconciliation_items as ri', 'ri.journal_line_id', '=', 'l.id')
            ->where('l.household_id', $rec->household_id)->where('l.account_id', $rec->account_id)
            ->where('l.entry_date', '<=', $rec->statement_date->format('Y-m-d'))
            ->where(fn ($q) => $q->whereNull('ri.id')->orWhere('ri.reconciliation_id', $rec->id))
            ->orderBy('l.entry_date')->orderBy('e.created_at')->orderBy('l.line_no')
            ->get(['l.id', 'l.entry_date', 'e.description', 'e.transaction_id', 'l.debit', 'l.credit', 'ri.id as item_id']);

        return $rows->map(fn ($r) => [
            'line_id' => (string) $r->id, 'date' => (string) $r->entry_date, 'description' => (string) $r->description,
            'transaction_id' => (string) $r->transaction_id, 'debit' => bcadd((string) $r->debit, '0', 4), 'credit' => bcadd((string) $r->credit, '0', 4),
            'cleared' => $r->item_id !== null,
        ])->all();
    }

    public function setCleared(string $householdId, string $reconciliationId, string $journalLineId, bool $cleared, string $userId): void
    {
        DB::transaction(function () use ($householdId, $reconciliationId, $journalLineId, $cleared, $userId) {
            $rec = Reconciliation::query()->where('household_id', $householdId)->whereKey($reconciliationId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Rekonsiliasi tidak ditemukan.');
            if ($rec->status !== 'open') {
                throw new DomainRuleViolation('Rekonsiliasi sudah selesai.');
            }
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $journalLineId) !== 1) {
                throw new DomainRuleViolation('Baris jurnal tidak valid.');
            }
            $line = DB::table('journal_lines')->where('household_id', $householdId)->where('id', $journalLineId)->first();
            if ($line === null || (string) $line->account_id !== $rec->account_id || (string) $line->entry_date > $rec->statement_date->format('Y-m-d')) {
                throw new DomainRuleViolation('Baris jurnal bukan milik akun ini atau melewati tanggal rekening koran.');
            }

            if ($cleared) {
                if (ReconciliationItem::query()->where('journal_line_id', $journalLineId)->where('reconciliation_id', '<>', $rec->id)->exists()) {
                    throw new DomainRuleViolation('Baris ini sudah di-clear pada rekonsiliasi lain.');
                }
                DB::table('reconciliation_items')->insertOrIgnore([
                    'id' => (string) Str::uuid7(), 'reconciliation_id' => $rec->id, 'journal_line_id' => $journalLineId, 'cleared_at' => now(),
                ]);
            } else {
                ReconciliationItem::query()->where('reconciliation_id', $rec->id)->where('journal_line_id', $journalLineId)->delete();
            }
            $this->auditor->record('finance.reconciliation.item', $householdId, 'reconciliation', $rec->id, ['cleared' => $cleared], $userId);
        });
    }

    /** @return array{cleared_balance: string, statement_balance: string, difference: string, book_balance: string, cleared_count: int} */
    public function summary(Reconciliation $rec): array
    {
        // Semua baris yang sudah di-clear untuk akun ini: pada rekonsiliasi selesai + yang sedang berjalan.
        $cleared = DB::table('reconciliation_items as ri')
            ->join('reconciliations as r', 'r.id', '=', 'ri.reconciliation_id')
            ->join('journal_lines as l', 'l.id', '=', 'ri.journal_line_id')
            ->where('r.account_id', $rec->account_id)
            ->where(fn ($q) => $q->where('r.status', 'completed')->orWhere('r.id', $rec->id))
            ->selectRaw('COALESCE(SUM(l.debit),0) - COALESCE(SUM(l.credit),0) AS n, COUNT(*) AS c')->first();
        $book = DB::table('journal_lines')->where('account_id', $rec->account_id)
            ->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) AS n')->value('n');

        $balance = bcadd((string) $cleared->n, '0', 4);
        $statement = Decimal::normalize((string) $rec->statement_balance);

        return [
            'cleared_balance' => $balance, 'statement_balance' => $statement, 'difference' => Decimal::sub($statement, $balance),
            'book_balance' => bcadd((string) $book, '0', 4), 'cleared_count' => (int) $cleared->c,
        ];
    }

    public function complete(string $householdId, string $reconciliationId, string $userId): Reconciliation
    {
        return DB::transaction(function () use ($householdId, $reconciliationId, $userId) {
            $rec = Reconciliation::query()->where('household_id', $householdId)->whereKey($reconciliationId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Rekonsiliasi tidak ditemukan.');
            if ($rec->status !== 'open') {
                throw new DomainRuleViolation('Rekonsiliasi sudah selesai.');
            }
            $summary = $this->summary($rec);
            if (! Decimal::isZero($summary['difference'])) {
                throw new DomainRuleViolation('Selisih masih '.$summary['difference'].'. Tandai item yang belum di-clear atau buat jurnal penyesuaian terlebih dahulu.');
            }
            $rec->forceFill(['status' => 'completed', 'cleared_balance' => $summary['cleared_balance'], 'completed_at' => now(), 'completed_by' => $userId])->save();
            $this->auditor->record('finance.reconciliation.completed', $householdId, 'reconciliation', $rec->id, ['account_id' => $rec->account_id], $userId);

            return $rec;
        });
    }

    public function cancel(string $householdId, string $reconciliationId, string $userId): void
    {
        $rec = $this->find($householdId, $reconciliationId) ?? throw new DomainRuleViolation('Rekonsiliasi tidak ditemukan.');
        if ($rec->status !== 'open') {
            throw new DomainRuleViolation('Rekonsiliasi yang sudah selesai tidak dapat dibatalkan.');
        }
        $rec->delete();
        $this->auditor->record('finance.reconciliation.cancelled', $householdId, 'reconciliation', $reconciliationId, [], $userId);
    }
}
