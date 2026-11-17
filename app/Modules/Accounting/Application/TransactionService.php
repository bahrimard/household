<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Data\PostedJournal;
use App\Modules\Accounting\Domain\AccountRef;
use App\Modules\Accounting\Domain\Amount;
use App\Modules\Accounting\Domain\JournalValidator;
use App\Modules\Accounting\Domain\PostingRules;
use App\Modules\Accounting\Domain\TransactionType;
use App\Modules\Accounting\Models\Counterparty;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Transaction;
use App\Modules\Accounting\Models\TransactionLine;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Siklus transaksi: draf → pending → (approve opsional) → posted → void (jurnal pembalik).
 * Transaksi posted tidak pernah diedit; koreksi lewat void lalu catat ulang.
 */
final class TransactionService
{
    public const PAYMENT_METHODS = ['cash', 'bank_transfer', 'e_wallet', 'card', 'qris', 'other'];

    public function __construct(
        private readonly AccountRefs $accounts,
        private readonly PostingService $posting,
        private readonly Auditor $auditor,
        private readonly HouseholdDirectory $households,
        private readonly MembershipLookup $memberships,
    ) {}

    public function find(string $householdId, string $transactionId): ?Transaction
    {
        if (! $this->isUuid($transactionId)) {
            return null;
        }

        return Transaction::query()->where('household_id', $householdId)->whereKey($transactionId)->first();
    }

    public function findOrFail(string $householdId, string $transactionId): Transaction
    {
        return $this->find($householdId, $transactionId) ?? abort(404);
    }

    /**
     * Buat draf. Dengan $idempotencyKey yang sama, mengembalikan transaksi yang sudah ada (bukan duplikat).
     *
     * @param  array<string, mixed>  $data  input pengguna (sudah divalidasi bentuknya)
     * @param  array{import_batch_id?: ?string, import_hash?: ?string, recurring_id?: ?string}  $internal  kolom khusus layanan impor/berulang
     * @return array{0: Transaction, 1: bool} [transaksi, apakah baru dibuat]
     */
    public function create(string $householdId, string $userId, array $data, ?string $idempotencyKey = null, array $internal = []): array
    {
        $key = $idempotencyKey !== null && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : null;
        if ($key !== null && mb_strlen($key) > 100) {
            throw new DomainRuleViolation('Idempotency key maksimal 100 karakter.', 'idempotency_key');
        }

        return DB::transaction(function () use ($householdId, $userId, $data, $key, $internal) {
            if ($key !== null) {
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['tx:'.$householdId.':'.$key]);
                $existing = Transaction::query()->where('household_id', $householdId)->where('idempotency_key', $key)->first();
                if ($existing !== null) {
                    return [$existing, false];
                }
            }

            ['columns' => $columns, 'lines' => $lines] = $this->normalize($householdId, $data);
            $transaction = Transaction::query()->create($columns + [
                'household_id' => $householdId,
                'status' => Transaction::DRAFT,
                'created_by' => $userId,
                'idempotency_key' => $key,
            ] + array_intersect_key($internal, array_flip(['import_batch_id', 'import_hash', 'recurring_id'])));
            $this->storeLines($transaction, $lines);
            $this->auditor->record('finance.transaction.created', $householdId, 'transaction', $transaction->id, ['type' => $transaction->type, 'amount' => $transaction->amount], $userId);

            return [$transaction, true];
        });
    }

    /**
     * Buat draf lalu (opsional) langsung posting dalam satu transaksi database: bila posting gagal, tidak ada draf yatim.
     * Pengulangan dengan idempotency key yang sama mengembalikan transaksi yang sudah ada tanpa memposting ulang.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Transaction, 1: bool}
     */
    public function record(string $householdId, string $userId, array $data, ?string $idempotencyKey, bool $post, bool $mayApprove): array
    {
        return DB::transaction(function () use ($householdId, $userId, $data, $idempotencyKey, $post, $mayApprove) {
            [$transaction, $created] = $this->create($householdId, $userId, $data, $idempotencyKey);
            if ($created && $post) {
                $this->post($householdId, $transaction->id, $userId, $mayApprove);
                $transaction->refresh();
            }

            return [$transaction, $created];
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(string $householdId, string $transactionId, string $userId, array $data): Transaction
    {
        return DB::transaction(function () use ($householdId, $transactionId, $userId, $data) {
            $transaction = $this->lock($householdId, $transactionId);
            if ($transaction->status !== Transaction::DRAFT) {
                throw new DomainRuleViolation('Hanya transaksi draf yang dapat diubah. Transaksi yang sudah diposting dikoreksi lewat void.');
            }
            ['columns' => $columns, 'lines' => $lines] = $this->normalize($householdId, $data);
            $transaction->forceFill($columns)->save();
            TransactionLine::query()->where('transaction_id', $transaction->id)->delete();
            $this->storeLines($transaction, $lines);
            $this->auditor->record('finance.transaction.updated', $householdId, 'transaction', $transaction->id, ['amount' => $transaction->amount], $userId);

            return $transaction;
        });
    }

    public function delete(string $householdId, string $transactionId, string $userId): void
    {
        DB::transaction(function () use ($householdId, $transactionId, $userId) {
            $transaction = $this->lock($householdId, $transactionId);
            if (! in_array($transaction->status, [Transaction::DRAFT, Transaction::PENDING], true)) {
                throw new DomainRuleViolation('Transaksi yang sudah diposting tidak dapat dihapus; gunakan void.');
            }
            DB::table('import_rows')->where('transaction_id', $transaction->id)->update(['transaction_id' => null, 'status' => 'valid']);
            $attachments = DB::table('transaction_attachments')->where('transaction_id', $transaction->id)->get(['disk', 'path']);
            $transaction->delete();
            foreach ($attachments as $a) {
                Storage::disk((string) $a->disk)->delete((string) $a->path);
            }
            $this->auditor->record('finance.transaction.deleted', $householdId, 'transaction', $transactionId, ['status' => $transaction->status], $userId);
        });
    }

    public function submit(string $householdId, string $transactionId, string $userId): Transaction
    {
        return DB::transaction(function () use ($householdId, $transactionId, $userId) {
            $transaction = $this->lock($householdId, $transactionId);
            if ($transaction->status !== Transaction::DRAFT) {
                throw new DomainRuleViolation('Hanya draf yang dapat diajukan.');
            }
            $this->assertPostable($transaction); // jangan mengajukan draf yang pasti gagal diposting
            $transaction->forceFill(['status' => Transaction::PENDING, 'submitted_at' => now()])->save();
            $this->auditor->record('finance.transaction.submitted', $householdId, 'transaction', $transaction->id, [], $userId);

            return $transaction;
        });
    }

    /** Kembalikan transaksi pending ke draf (membatalkan persetujuan bila ada). */
    public function returnToDraft(string $householdId, string $transactionId, string $userId): Transaction
    {
        return DB::transaction(function () use ($householdId, $transactionId, $userId) {
            $transaction = $this->lock($householdId, $transactionId);
            if ($transaction->status !== Transaction::PENDING) {
                throw new DomainRuleViolation('Hanya transaksi pending yang dapat dikembalikan ke draf.');
            }
            $transaction->forceFill(['status' => Transaction::DRAFT, 'approved_by' => null, 'approved_at' => null])->save();
            $this->auditor->record('finance.transaction.returned', $householdId, 'transaction', $transaction->id, [], $userId);

            return $transaction;
        });
    }

    public function approve(string $householdId, string $transactionId, string $userId): Transaction
    {
        return DB::transaction(function () use ($householdId, $transactionId, $userId) {
            $transaction = $this->lock($householdId, $transactionId);
            if ($transaction->status !== Transaction::PENDING) {
                throw new DomainRuleViolation('Hanya transaksi pending yang dapat disetujui.');
            }
            $transaction->forceFill(['approved_by' => $userId, 'approved_at' => now()])->save();
            $this->auditor->record('finance.transaction.approved', $householdId, 'transaction', $transaction->id, [], $userId);

            return $transaction;
        });
    }

    /**
     * Posting. Transaksi pending wajib sudah disetujui, kecuali pemosting berhak menyetujui ($mayApprove) —
     * maka persetujuan dicatat otomatis atas namanya. Draf dapat langsung diposting (approval bersifat opsional).
     */
    public function post(string $householdId, string $transactionId, string $userId, bool $mayApprove = false): PostedJournal
    {
        return DB::transaction(function () use ($householdId, $transactionId, $userId, $mayApprove) {
            $transaction = $this->lock($householdId, $transactionId);

            if ($transaction->status === Transaction::PENDING && $transaction->approved_by === null) {
                if (! $mayApprove) {
                    throw new DomainRuleViolation('Transaksi menunggu persetujuan sebelum dapat diposting.');
                }
                $transaction->forceFill(['approved_by' => $userId, 'approved_at' => now()])->save();
                $this->auditor->record('finance.transaction.approved', $householdId, 'transaction', $transaction->id, ['auto' => true], $userId);
            }

            return $this->posting->postTransaction($householdId, $transactionId, $this->buildLines($transaction), $userId);
        });
    }

    public function void(string $householdId, string $transactionId, string $userId, string $reason): string
    {
        $transaction = $this->findOrFail($householdId, $transactionId);
        if ($transaction->status !== Transaction::POSTED) {
            throw new DomainRuleViolation('Hanya transaksi yang sudah diposting yang dapat di-void.');
        }
        // Jurnal buatan modul Aset (perolehan, penyusutan, pelepasan) dan pembelian yang sudah didaftarkan sebagai aset
        // dibukukan bersama registri aset; membatalkannya dari sini membuat buku besar menyimpang dari register.
        if ($transaction->source_type === 'asset' || $transaction->asset_id !== null) {
            throw new DomainRuleViolation('Transaksi ini terkait aset dan tidak dapat di-void dari Keuangan. Catat pelepasan atau penghapusan aset di menu Aset.');
        }
        $entryId = JournalEntry::query()->where('transaction_id', $transaction->id)->whereNull('reversal_of_id')->value('id')
            ?? throw new DomainRuleViolation('Jurnal transaksi tidak ditemukan.');

        return $this->posting->reverse($householdId, (string) $entryId, $reason, $userId);
    }

    /** @return list<JournalLineData> jurnal yang akan/ telah dibentuk untuk transaksi draf */
    public function buildLines(Transaction $transaction): array
    {
        if ($transaction->is_advanced) {
            return TransactionLine::query()->where('transaction_id', $transaction->id)->orderBy('position')->get()
                ->map(fn (TransactionLine $l) => new JournalLineData($l->account_id, (string) $l->debit, (string) $l->credit, $l->memo, $l->person_id))
                ->all();
        }

        $refs = $this->accounts->load($transaction->household_id, [$transaction->from_account_id, $transaction->to_account_id, $transaction->category_account_id]);

        return PostingRules::lines(
            TransactionType::from($transaction->type),
            (string) $transaction->amount,
            $transaction->from_account_id !== null ? ($refs[$transaction->from_account_id] ?? null) : null,
            $transaction->to_account_id !== null ? ($refs[$transaction->to_account_id] ?? null) : null,
            $transaction->category_account_id !== null ? ($refs[$transaction->category_account_id] ?? null) : null,
            $transaction->person_id,
        );
    }

    private function assertPostable(Transaction $transaction): void
    {
        $lines = $this->buildLines($transaction);
        $refs = $this->accounts->load($transaction->household_id, array_map(fn (JournalLineData $l) => $l->accountId, $lines));
        JournalValidator::assertAccounts($transaction->household_id, trim($transaction->currency), JournalValidator::normalize($lines), $refs);
    }

    private function lock(string $householdId, string $transactionId): Transaction
    {
        if (! $this->isUuid($transactionId)) {
            throw new DomainRuleViolation('Transaksi tidak ditemukan.');
        }

        return Transaction::query()->where('household_id', $householdId)->whereKey($transactionId)->lockForUpdate()->first()
            ?? throw new DomainRuleViolation('Transaksi tidak ditemukan.');
    }

    /**
     * Validasi input tanpa menyimpan (dipakai transaksi berulang).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> kolom transaksi yang sudah dinormalkan
     */
    public function validate(string $householdId, array $data): array
    {
        return $this->normalize($householdId, $data)['columns'];
    }

    /**
     * Validasi + normalisasi input menjadi kolom transaksi dan baris eksplisit.
     *
     * @param  array<string, mixed>  $data
     * @return array{columns: array<string, mixed>, lines: list<JournalLineData>}
     */
    private function normalize(string $householdId, array $data): array
    {
        $type = TransactionType::tryFrom((string) ($data['type'] ?? '')) ?? throw new DomainRuleViolation('Tipe transaksi tidak valid.', 'type');
        $date = (string) ($data['occurred_on'] ?? '');
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date || (int) $d->format('Y') < 1970 || (int) $d->format('Y') > ((int) date('Y')) + 10) {
            throw new DomainRuleViolation('Tanggal transaksi tidak valid.', 'occurred_on');
        }
        $description = trim((string) ($data['description'] ?? ''));
        if ($description === '' || mb_strlen($description) > 500) {
            throw new DomainRuleViolation('Deskripsi wajib diisi (maksimal 500 karakter).', 'description');
        }
        $household = $this->households->findHousehold($householdId) ?? throw new DomainRuleViolation('Rumah tangga tidak ditemukan.');
        $currency = strtoupper($household->baseCurrency);

        $paymentMethod = $data['payment_method'] ?? null;
        if ($paymentMethod !== null && $paymentMethod !== '' && ! in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            throw new DomainRuleViolation('Metode pembayaran tidak valid.', 'payment_method');
        }
        $personId = $this->nullable($data['person_id'] ?? null);
        if ($personId !== null && (! $this->isUuid($personId) || ! $this->memberships->isActiveMemberPerson($personId, $householdId))) {
            throw new DomainRuleViolation('Anggota yang dipilih bukan anggota aktif rumah tangga ini.', 'person_id');
        }
        $counterpartyId = $this->nullable($data['counterparty_id'] ?? null);
        if ($counterpartyId !== null && (! $this->isUuid($counterpartyId)
            || ! Counterparty::query()->where('household_id', $householdId)->whereKey($counterpartyId)->exists())) {
            throw new DomainRuleViolation('Lawan transaksi tidak ditemukan.', 'counterparty_id');
        }
        $activityId = $this->nullable($data['activity_id'] ?? null);
        if ($activityId !== null && ! $this->isUuid($activityId)) {
            throw new DomainRuleViolation('ID aktivitas tidak valid.', 'activity_id');
        }

        $columns = [
            'type' => $type->value,
            'occurred_on' => $date,
            'description' => $description,
            'currency' => $currency,
            'person_id' => $personId,
            'counterparty_id' => $counterpartyId,
            'payment_method' => $this->nullable($paymentMethod),
            'reference_no' => $this->limited($data['reference_no'] ?? null, 100, 'reference_no'),
            'notes' => $this->limited($data['notes'] ?? null, 5000, 'notes'),
            'activity_id' => $activityId,
        ];

        $rawLines = array_values(array_filter((array) ($data['lines'] ?? []), fn ($l) => is_array($l) && (($l['account_id'] ?? '') !== '' || ($l['debit'] ?? '') !== '' || ($l['credit'] ?? '') !== '')));

        if ($rawLines !== []) {
            $lines = [];
            foreach ($rawLines as $i => $l) {
                $debit = ($l['debit'] ?? '') === '' ? '0' : $l['debit'];
                $credit = ($l['credit'] ?? '') === '' ? '0' : $l['credit'];
                $linePerson = $this->nullable($l['person_id'] ?? null);
                if ($linePerson !== null && (! $this->isUuid($linePerson) || ! $this->memberships->isActiveMemberPerson($linePerson, $householdId))) {
                    throw new DomainRuleViolation('Anggota pada baris '.($i + 1).' bukan anggota aktif rumah tangga ini.', "lines.{$i}.person_id");
                }
                $lines[] = new JournalLineData((string) ($l['account_id'] ?? ''), Amount::parse($debit, "lines.{$i}.debit"), Amount::parse($credit, "lines.{$i}.credit"), $this->limited($l['memo'] ?? null, 255, "lines.{$i}.memo"), $linePerson);
            }
            $lines = JournalValidator::normalize($lines);
            $refs = $this->accounts->load($householdId, array_map(fn (JournalLineData $l) => $l->accountId, $lines));
            JournalValidator::assertAccounts($householdId, $currency, $lines, $refs);
            JournalValidator::assertBalanced($lines);
            PostingRules::assertExplicitLines($type, $lines, $refs);
            [$total] = JournalValidator::totals($lines);

            return ['columns' => $columns + [
                'amount' => $total, 'is_advanced' => true,
                'from_account_id' => null, 'to_account_id' => null, 'category_account_id' => null,
            ], 'lines' => $lines];
        }

        if (! $type->hasSimpleRule()) {
            throw new DomainRuleViolation('Tipe '.$type->label().' wajib memakai baris jurnal eksplisit (formulir lanjutan).', 'lines');
        }

        $amount = Amount::parsePositive($data['amount'] ?? null);
        $ids = [];
        foreach (['from_account_id', 'to_account_id', 'category_account_id'] as $field) {
            $ids[$field] = $this->nullable($data[$field] ?? null);
        }
        $refs = $this->accounts->load($householdId, array_values($ids));
        foreach ($ids as $field => $id) {
            if ($id !== null && ! isset($refs[$id])) {
                throw new DomainRuleViolation('Akun tidak ditemukan pada rumah tangga ini.', $field);
            }
        }
        $lines = PostingRules::lines($type, $amount, $this->ref($refs, $ids['from_account_id']), $this->ref($refs, $ids['to_account_id']), $this->ref($refs, $ids['category_account_id']), $personId);
        JournalValidator::assertAccounts($householdId, $currency, $lines, $refs);

        return ['columns' => $columns + ['amount' => $amount, 'is_advanced' => false] + $ids, 'lines' => []];
    }

    /**
     * @param  array<string, AccountRef>  $refs
     */
    private function ref(array $refs, ?string $id): ?AccountRef
    {
        return $id !== null ? ($refs[$id] ?? null) : null;
    }

    /** @param  list<JournalLineData>  $lines */
    private function storeLines(Transaction $transaction, array $lines): void
    {
        foreach ($lines as $i => $line) {
            TransactionLine::query()->create([
                'transaction_id' => $transaction->id, 'account_id' => $line->accountId,
                'debit' => $line->debit, 'credit' => $line->credit, 'memo' => $line->memo,
                'person_id' => $line->personId, 'position' => $i + 1,
            ]);
        }
    }

    private function nullable(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : $value;

        return $value === null || $value === '' ? null : (string) $value;
    }

    private function limited(mixed $value, int $max, string $field): ?string
    {
        $value = $this->nullable($value);
        if ($value !== null && mb_strlen($value) > $max) {
            throw new DomainRuleViolation("Maksimal {$max} karakter.", $field);
        }

        return $value;
    }

    private function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }
}
