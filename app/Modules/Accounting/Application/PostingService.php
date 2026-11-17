<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Contracts\JournalPoster;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Data\PostedJournal;
use App\Modules\Accounting\Data\PostJournal;
use App\Modules\Accounting\Domain\JournalValidator;
use App\Modules\Accounting\Domain\PostingRules;
use App\Modules\Accounting\Domain\TransactionType;
use App\Modules\Accounting\Models\Counterparty;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Transaction;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Satu-satunya jalur penulisan ke buku besar. Semua penulisan jurnal berlangsung di DB::transaction dengan
 * kunci baris (akun, periode) dan kunci advisory untuk idempotensi, sehingga posting bersamaan aman.
 */
final class PostingService implements JournalPoster
{
    public function __construct(
        private readonly AccountRefs $accounts,
        private readonly PeriodService $periods,
        private readonly Auditor $auditor,
        private readonly HouseholdDirectory $households,
        private readonly MembershipLookup $memberships,
    ) {}

    /** Kontrak lintas modul: bungkus jurnal berimbang dalam transaksi berstatus posted. */
    public function post(PostJournal $command): PostedJournal
    {
        $type = TransactionType::tryFrom($command->transactionType)
            ?? throw new DomainRuleViolation('Tipe transaksi tidak dikenal: '.$command->transactionType, 'transactionType');
        $key = $command->idempotencyKey !== null && $command->idempotencyKey !== '' ? $command->idempotencyKey : null;
        if ($key !== null && mb_strlen($key) > 100) {
            throw new DomainRuleViolation('Idempotency key maksimal 100 karakter.', 'idempotencyKey');
        }
        $date = $this->validDate($command->entryDate);
        $household = $this->households->findHousehold($command->householdId) ?? throw new DomainRuleViolation('Rumah tangga tidak ditemukan.');
        $description = trim($command->description);
        if ($description === '' || mb_strlen($description) > 500) {
            throw new DomainRuleViolation('Deskripsi wajib diisi (maksimal 500 karakter).', 'description');
        }

        return DB::transaction(function () use ($command, $type, $key, $date, $household, $description) {
            if ($key !== null) {
                $this->lockKey($command->householdId, $key);
                $existing = Transaction::query()->where('household_id', $command->householdId)->where('idempotency_key', $key)->first();
                if ($existing !== null) {
                    return $this->postedJournalOf($existing);
                }
            }

            $lines = JournalValidator::normalize($command->lines);
            $refs = $this->accounts->load($command->householdId, array_map(fn (JournalLineData $l) => $l->accountId, $lines), lock: true);
            $currency = strtoupper($household->baseCurrency);
            JournalValidator::assertAccounts($command->householdId, $currency, $lines, $refs);
            JournalValidator::assertBalanced($lines);
            PostingRules::assertExplicitLines($type, $lines, $refs);
            $this->assertPersons($command->householdId, array_map(fn (JournalLineData $l) => $l->personId, $lines));
            if ($command->counterpartyId !== null
                && ! Counterparty::query()->where('household_id', $command->householdId)->whereKey($command->counterpartyId)->exists()) {
                throw new DomainRuleViolation('Lawan transaksi tidak ditemukan.', 'counterpartyId');
            }
            $this->periods->assertOpen($command->householdId, $date, lock: true);

            [$total] = JournalValidator::totals($lines);
            $now = now();
            $transaction = Transaction::query()->create([
                'household_id' => $command->householdId,
                'type' => $type->value,
                'status' => Transaction::POSTED,
                'occurred_on' => $date,
                'description' => $description,
                'amount' => $total,
                'currency' => $currency,
                'counterparty_id' => $command->counterpartyId,
                'reference_no' => $command->reference,
                'is_advanced' => true,
                'created_by' => $command->userId,
                'posted_at' => $now,
                'posted_by' => $command->userId,
                'idempotency_key' => $key,
                'activity_id' => $command->activityId,
                'source_type' => $command->sourceType,
                'source_id' => $command->sourceId,
            ]);

            $entry = $this->writeEntry($transaction, $date, $description, $lines, $command->userId, null, $command->reference);
            $this->auditor->record('finance.transaction.posted', $command->householdId, 'transaction', $transaction->id, [
                'type' => $type->value, 'amount' => $total, 'journal_entry_id' => $entry->id, 'source' => $command->sourceType ?? 'direct',
            ], $command->userId);

            return new PostedJournal($transaction->id, $entry->id);
        });
    }

    /**
     * Posting sebuah transaksi draf/pending (dipakai TransactionService). Idempoten: transaksi yang sudah posted
     * mengembalikan jurnalnya tanpa menulis ulang.
     *
     * @param  list<JournalLineData>  $lines  jurnal yang sudah dibentuk dari aturan tipe atau baris eksplisit
     */
    public function postTransaction(string $householdId, string $transactionId, array $lines, string $userId): PostedJournal
    {
        return DB::transaction(function () use ($householdId, $transactionId, $lines, $userId) {
            $transaction = Transaction::query()->where('household_id', $householdId)->whereKey($transactionId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Transaksi tidak ditemukan.');
            if ($transaction->status === Transaction::POSTED) {
                return $this->postedJournalOf($transaction);
            }
            if (! in_array($transaction->status, [Transaction::DRAFT, Transaction::PENDING], true)) {
                throw new DomainRuleViolation('Hanya transaksi draf atau pending yang dapat diposting.');
            }

            $date = $transaction->occurred_on->format('Y-m-d');
            $lines = JournalValidator::normalize($lines);
            $refs = $this->accounts->load($householdId, array_map(fn (JournalLineData $l) => $l->accountId, $lines), lock: true);
            JournalValidator::assertAccounts($householdId, trim($transaction->currency), $lines, $refs);
            JournalValidator::assertBalanced($lines);
            PostingRules::assertExplicitLines(TransactionType::from($transaction->type), $lines, $refs);
            $this->assertPersons($householdId, array_map(fn (JournalLineData $l) => $l->personId, $lines));
            $this->periods->assertOpen($householdId, $date, lock: true);

            $entry = $this->writeEntry($transaction, $date, $transaction->description, $lines, $userId, null, $transaction->reference_no);
            [$total] = JournalValidator::totals($lines);
            $transaction->forceFill([
                'status' => Transaction::POSTED, 'amount' => $total, 'posted_at' => now(), 'posted_by' => $userId,
            ])->save();
            $this->auditor->record('finance.transaction.posted', $householdId, 'transaction', $transaction->id, [
                'type' => $transaction->type, 'amount' => $total, 'journal_entry_id' => $entry->id,
            ], $userId);

            return new PostedJournal($transaction->id, $entry->id);
        });
    }

    public function reverse(string $householdId, string $journalEntryId, string $reason, string $userId): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainRuleViolation('Alasan pembatalan wajib diisi.', 'reason');
        }
        if (mb_strlen($reason) > 1000) {
            throw new DomainRuleViolation('Alasan pembatalan maksimal 1000 karakter.', 'reason');
        }
        $household = $this->households->findHousehold($householdId) ?? throw new DomainRuleViolation('Rumah tangga tidak ditemukan.');

        return DB::transaction(function () use ($householdId, $journalEntryId, $reason, $userId, $household) {
            $entry = JournalEntry::query()->where('household_id', $householdId)->whereKey($journalEntryId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Jurnal tidak ditemukan.');
            $transaction = Transaction::query()->where('household_id', $householdId)->whereKey($entry->transaction_id)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Transaksi sumber tidak ditemukan.');

            if ($entry->reversal_of_id !== null) {
                throw new DomainRuleViolation('Jurnal pembalik tidak dapat dibalik lagi.');
            }
            if ($transaction->status === Transaction::VOIDED
                || JournalEntry::query()->where('reversal_of_id', $entry->id)->exists()) {
                throw new DomainRuleViolation('Jurnal ini sudah dibalik.');
            }

            // Pembalik dicatat di periode berjalan (atau tanggal asli bila lebih baru); periode lama yang ditutup tetap utuh.
            $today = CarbonImmutable::now($household->timezone)->format('Y-m-d');
            $date = max($entry->entry_date->format('Y-m-d'), $today);
            $this->periods->assertOpen($householdId, $date, lock: true);

            $original = DB::table('journal_lines')->where('journal_entry_id', $entry->id)->orderBy('line_no')->get();
            $lines = [];
            foreach ($original as $line) {
                $lines[] = new JournalLineData(
                    (string) $line->account_id,
                    debit: Decimal::normalize((string) $line->credit),
                    credit: Decimal::normalize((string) $line->debit),
                    memo: $line->memo !== null ? (string) $line->memo : null,
                    personId: $line->person_id !== null ? (string) $line->person_id : null,
                );
            }

            $reversal = $this->writeEntry($transaction, $date, 'Pembalik: '.$entry->description, $lines, $userId, $entry->id, $transaction->reference_no);
            $transaction->forceFill([
                'status' => Transaction::VOIDED, 'voided_at' => now(), 'voided_by' => $userId,
                'void_reason' => $reason, 'reversal_journal_entry_id' => $reversal->id,
            ])->save();
            $this->auditor->record('finance.transaction.voided', $householdId, 'transaction', $transaction->id, [
                'reversal_journal_entry_id' => $reversal->id, 'original_journal_entry_id' => $entry->id,
            ], $userId);

            return $reversal->id;
        });
    }

    /** @param  list<JournalLineData>  $lines */
    private function writeEntry(Transaction $transaction, string $date, string $description, array $lines, string $userId, ?string $reversalOf, ?string $reference): JournalEntry
    {
        $entry = JournalEntry::query()->create([
            'household_id' => $transaction->household_id,
            'transaction_id' => $transaction->id,
            'entry_date' => $date,
            'description' => mb_substr($description, 0, 500),
            'reference' => $reference,
            'currency' => trim($transaction->currency),
            'reversal_of_id' => $reversalOf,
            'posted_by' => $userId,
        ]);

        $now = now();
        $rows = [];
        foreach ($lines as $i => $line) {
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'journal_entry_id' => $entry->id,
                'household_id' => $transaction->household_id,
                'account_id' => $line->accountId,
                'entry_date' => $date,
                'debit' => $line->debit,
                'credit' => $line->credit,
                'memo' => $line->memo !== null ? mb_substr($line->memo, 0, 255) : null,
                'person_id' => $line->personId,
                'line_no' => $i + 1,
                'created_at' => $now,
            ];
        }
        DB::table('journal_lines')->insert($rows);

        return $entry;
    }

    private function postedJournalOf(Transaction $transaction): PostedJournal
    {
        $entryId = JournalEntry::query()->where('transaction_id', $transaction->id)->whereNull('reversal_of_id')->orderBy('created_at')->value('id');
        if ($entryId === null) {
            throw new DomainRuleViolation('Transaksi dengan idempotency key yang sama belum diposting.');
        }

        return new PostedJournal($transaction->id, (string) $entryId);
    }

    private function lockKey(string $householdId, string $key): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['tx:'.$householdId.':'.$key]);
    }

    /** @param  list<string|null>  $personIds */
    private function assertPersons(string $householdId, array $personIds): void
    {
        foreach (array_unique(array_filter($personIds)) as $personId) {
            if (! $this->memberships->isActiveMemberPerson($personId, $householdId)) {
                throw new DomainRuleViolation('Anggota yang dipilih bukan anggota aktif rumah tangga ini.', 'person_id');
            }
        }
    }

    private function validDate(string $date): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new DomainRuleViolation('Tanggal harus berformat Y-m-d.', 'entryDate');
        }

        return $date;
    }
}
