<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Models\AccountingPeriod;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/** Periode akuntansi: open → closed (dapat dibuka lagi) → locked (permanen). Posting ke periode tertutup/terkunci ditolak. */
final class PeriodService
{
    public function __construct(private readonly Auditor $auditor) {}

    /** @return list<AccountingPeriod> */
    public function list(string $householdId): array
    {
        return AccountingPeriod::query()->where('household_id', $householdId)->orderByDesc('start_date')->get()->all();
    }

    public function create(string $householdId, string $userId, string $name, string $start, string $end): AccountingPeriod
    {
        if (! $this->validDate($start) || ! $this->validDate($end) || $end < $start) {
            throw new DomainRuleViolation('Rentang periode tidak valid.', 'end_date');
        }

        return DB::transaction(function () use ($householdId, $userId, $name, $start, $end) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['period:'.$householdId]);
            $overlap = AccountingPeriod::query()->where('household_id', $householdId)
                ->where('start_date', '<=', $end)->where('end_date', '>=', $start)->exists();
            if ($overlap) {
                throw new DomainRuleViolation('Rentang tumpang tindih dengan periode lain.', 'start_date');
            }
            $period = AccountingPeriod::query()->create([
                'household_id' => $householdId, 'name' => trim($name) !== '' ? trim($name) : "{$start} – {$end}",
                'start_date' => $start, 'end_date' => $end, 'status' => 'open',
            ]);
            $this->auditor->record('finance.period.created', $householdId, 'accounting_period', $period->id, ['start' => $start, 'end' => $end], $userId);

            return $period;
        });
    }

    public function close(string $householdId, string $periodId, string $userId): AccountingPeriod
    {
        return $this->transition($householdId, $periodId, $userId, 'open', 'closed', 'finance.period.closed', 'Hanya periode terbuka yang dapat ditutup.');
    }

    public function reopen(string $householdId, string $periodId, string $userId): AccountingPeriod
    {
        return $this->transition($householdId, $periodId, $userId, 'closed', 'open', 'finance.period.reopened', 'Hanya periode tertutup yang dapat dibuka kembali (periode terkunci permanen).');
    }

    public function lock(string $householdId, string $periodId, string $userId): AccountingPeriod
    {
        return $this->transition($householdId, $periodId, $userId, ['open', 'closed'], 'locked', 'finance.period.locked', 'Periode sudah terkunci.');
    }

    /**
     * Tolak bila $date jatuh pada periode tertutup/terkunci. Dengan $lock, baris periode dikunci sehingga
     * penutupan periode yang bersamaan menunggu posting yang sedang berjalan.
     */
    public function assertOpen(string $householdId, string $date, bool $lock = false): void
    {
        $query = AccountingPeriod::query()->where('household_id', $householdId)
            ->whereIn('status', ['closed', 'locked'])->where('start_date', '<=', $date)->where('end_date', '>=', $date);
        if ($lock) {
            $query->lockForUpdate();
        }
        $period = $query->first();
        if ($period !== null) {
            $state = $period->status === 'locked' ? 'terkunci' : 'ditutup';
            throw new DomainRuleViolation("Periode {$period->name} sudah {$state}; tidak dapat memposting pada tanggal {$date}.", 'occurred_on');
        }
    }

    /** @param  string|list<string>  $from */
    private function transition(string $householdId, string $periodId, string $userId, string|array $from, string $to, string $action, string $error): AccountingPeriod
    {
        return DB::transaction(function () use ($householdId, $periodId, $userId, $from, $to, $action, $error) {
            $period = AccountingPeriod::query()->where('household_id', $householdId)->whereKey($periodId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Periode tidak ditemukan.');
            if (! in_array($period->status, (array) $from, true)) {
                throw new DomainRuleViolation($error);
            }
            $period->status = $to;
            if ($to === 'closed') {
                $period->closed_at = now();
                $period->closed_by = $userId;
            } elseif ($to === 'open') {
                $period->closed_at = null;
                $period->closed_by = null;
            } else {
                $period->locked_at = now();
                $period->locked_by = $userId;
            }
            $period->save();
            $this->auditor->record($action, $householdId, 'accounting_period', $period->id, ['name' => $period->name], $userId);

            return $period;
        });
    }

    private function validDate(string $date): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $d !== false && $d->format('Y-m-d') === $date;
    }
}
