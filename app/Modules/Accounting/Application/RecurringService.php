<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Domain\Periodicity;
use App\Modules\Accounting\Models\RecurringTransaction;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/** Transaksi berulang: dijalankan harian oleh `accounting:run-recurring`; idempoten per (transaksi berulang, tanggal). */
final class RecurringService
{
    private const MAX_CATCH_UP = 400;

    public function __construct(
        private readonly TransactionService $transactions,
        private readonly Auditor $auditor,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(string $householdId, string $userId, array $data): RecurringTransaction
    {
        $frequency = (string) ($data['frequency'] ?? '');
        if (! in_array($frequency, Periodicity::FREQUENCIES, true)) {
            throw new DomainRuleViolation('Frekuensi tidak valid.', 'frequency');
        }
        $interval = (int) ($data['interval_n'] ?? 1);
        if ($interval < 1 || $interval > 366) {
            throw new DomainRuleViolation('Interval harus antara 1 dan 366.', 'interval_n');
        }
        if (! in_array($data['type'] ?? '', ['income', 'expense', 'transfer'], true)) {
            throw new DomainRuleViolation('Transaksi berulang hanya untuk pemasukan, pengeluaran, atau transfer.', 'type');
        }
        $start = (string) ($data['start_date'] ?? '');
        $end = ($data['end_date'] ?? '') === '' ? null : (string) $data['end_date'];
        foreach ([$start, $end] as $d) {
            if ($d !== null && (\DateTimeImmutable::createFromFormat('!Y-m-d', $d) === false || \DateTimeImmutable::createFromFormat('!Y-m-d', $d)->format('Y-m-d') !== $d)) {
                throw new DomainRuleViolation('Tanggal tidak valid.', 'start_date');
            }
        }
        if ($end !== null && $end < $start) {
            throw new DomainRuleViolation('Tanggal akhir tidak boleh sebelum tanggal mulai.', 'end_date');
        }
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            throw new DomainRuleViolation('Nama wajib diisi (maksimal 150 karakter).', 'name');
        }

        // Validasi struktur akun lewat aturan posting yang sama dengan transaksi biasa (uji-coba pembuatan draf lalu dibatalkan).
        $probe = [
            'type' => $data['type'], 'occurred_on' => $start, 'description' => $data['description'] ?? $name, 'amount' => $data['amount'] ?? null,
            'from_account_id' => $data['from_account_id'] ?? null, 'to_account_id' => $data['to_account_id'] ?? null,
            'category_account_id' => $data['category_account_id'] ?? null, 'person_id' => $data['person_id'] ?? null,
            'counterparty_id' => $data['counterparty_id'] ?? null,
        ];

        $columns = $this->transactions->validate($householdId, $probe);
        $columns = array_intersect_key($columns, array_flip(['type', 'amount', 'currency', 'from_account_id', 'to_account_id', 'category_account_id', 'person_id', 'counterparty_id', 'description']));

        return DB::transaction(function () use ($householdId, $userId, $data, $columns, $frequency, $interval, $start, $end, $name) {
            $recurring = RecurringTransaction::query()->create($columns + [
                'household_id' => $householdId, 'name' => $name, 'frequency' => $frequency, 'interval_n' => $interval,
                'start_date' => $start, 'end_date' => $end, 'next_run_on' => $start, 'runs_count' => 0,
                'auto_post' => (bool) ($data['auto_post'] ?? false), 'is_active' => true, 'created_by' => $userId,
            ]);
            $this->auditor->record('finance.recurring.created', $householdId, 'recurring_transaction', $recurring->id, ['frequency' => $frequency], $userId);

            return $recurring;
        });
    }

    public function setActive(string $householdId, string $id, string $userId, bool $active): RecurringTransaction
    {
        $recurring = RecurringTransaction::query()->where('household_id', $householdId)->whereKey($id)->first() ?? throw new DomainRuleViolation('Transaksi berulang tidak ditemukan.');
        $recurring->forceFill(['is_active' => $active])->save();
        $this->auditor->record($active ? 'finance.recurring.resumed' : 'finance.recurring.paused', $householdId, 'recurring_transaction', $recurring->id, [], $userId);

        return $recurring;
    }

    /** Hapus hanya bila belum pernah menghasilkan transaksi; selain itu jeda saja. */
    public function delete(string $householdId, string $id, string $userId): void
    {
        $recurring = RecurringTransaction::query()->where('household_id', $householdId)->whereKey($id)->first() ?? throw new DomainRuleViolation('Transaksi berulang tidak ditemukan.');
        if (DB::table('transactions')->where('recurring_id', $recurring->id)->exists()) {
            throw new DomainRuleViolation('Sudah menghasilkan transaksi; jeda saja agar riwayat tetap utuh.');
        }
        $recurring->delete();
        $this->auditor->record('finance.recurring.deleted', $householdId, 'recurring_transaction', $id, [], $userId);
    }

    /**
     * Jalankan semua yang jatuh tempo pada/ sebelum $today.
     *
     * @return array{created: int, posted: int, failed: int}
     */
    public function runDue(?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $stats = ['created' => 0, 'posted' => 0, 'failed' => 0];

        RecurringTransaction::query()->where('is_active', true)->whereNotNull('next_run_on')->where('next_run_on', '<=', $today)
            ->orderBy('next_run_on')->each(function (RecurringTransaction $recurring) use ($today, &$stats) {
                $result = $this->runOne($recurring->id, $today);
                $stats['created'] += $result['created'];
                $stats['posted'] += $result['posted'];
                $stats['failed'] += $result['failed'];
            });

        return $stats;
    }

    /** @return array{created: int, posted: int, failed: int} */
    public function runOne(string $recurringId, string $today): array
    {
        $stats = ['created' => 0, 'posted' => 0, 'failed' => 0];

        DB::transaction(function () use ($recurringId, $today, &$stats) {
            $recurring = RecurringTransaction::query()->whereKey($recurringId)->lockForUpdate()->first();
            if ($recurring === null || ! $recurring->is_active || $recurring->next_run_on === null) {
                return;
            }
            $start = $recurring->start_date->format('Y-m-d');
            $end = $recurring->end_date?->format('Y-m-d');

            for ($i = 0; $i < self::MAX_CATCH_UP; $i++) {
                $date = Periodicity::occurrence($start, $recurring->frequency, $recurring->interval_n, $recurring->runs_count);
                if ($date > $today || ($end !== null && $date > $end)) {
                    break;
                }

                try {
                    [$transaction, $created] = $this->transactions->create($recurring->household_id, $recurring->created_by, [
                        'type' => $recurring->type, 'occurred_on' => $date, 'description' => $recurring->description,
                        'amount' => $recurring->amount, 'from_account_id' => $recurring->from_account_id, 'to_account_id' => $recurring->to_account_id,
                        'category_account_id' => $recurring->category_account_id, 'person_id' => $recurring->person_id,
                        'counterparty_id' => $recurring->counterparty_id,
                    ], 'recurring:'.$recurring->id.':'.$date, ['recurring_id' => $recurring->id]);
                } catch (DomainRuleViolation $e) {
                    // Konfigurasi rusak (akun dinonaktifkan dll.): jeda agar tidak diulang tiap hari, dan catat.
                    $recurring->forceFill(['is_active' => false])->save();
                    $this->auditor->record('finance.recurring.failed', $recurring->household_id, 'recurring_transaction', $recurring->id, ['reason' => $e->getMessage()], $recurring->created_by);
                    $stats['failed']++;

                    return;
                }

                if ($created) {
                    $stats['created']++;
                    if ($recurring->auto_post) {
                        try {
                            DB::transaction(fn () => $this->transactions->post($recurring->household_id, $transaction->id, $recurring->created_by, true));
                            $stats['posted']++;
                        } catch (DomainRuleViolation $e) {
                            $stats['failed']++; // tetap sebagai draf untuk ditinjau (mis. periode terkunci)
                            $this->auditor->record('finance.recurring.post_failed', $recurring->household_id, 'transaction', $transaction->id, ['reason' => $e->getMessage()], $recurring->created_by);
                        }
                    }
                }

                $recurring->runs_count = $recurring->runs_count + 1;
                $recurring->setAttribute('last_run_on', $date);
                $next = Periodicity::occurrence($start, $recurring->frequency, $recurring->interval_n, $recurring->runs_count);
                if ($end !== null && $next > $end) {
                    $recurring->setAttribute('next_run_on', null);
                    $recurring->is_active = false;
                } else {
                    $recurring->setAttribute('next_run_on', $next);
                }
            }
            $recurring->save();
        });

        return $stats;
    }
}
