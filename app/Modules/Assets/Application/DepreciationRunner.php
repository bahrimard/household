<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Accounting\Contracts\JournalPoster;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Data\PostJournal;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\DepreciationSchedule;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Memposting baris jadwal penyusutan yang jatuh tempo: Dr 5830 Beban Penyusutan / Cr 1590 Akumulasi Penyusutan.
 *
 * Aman dijalankan ulang dan paralel: tiap baris diproses dalam transaksi sendiri dengan lockForUpdate dan pemeriksaan
 * status ulang; jurnalnya juga idempoten lewat kunci "asset-dep:{id baris}". Bila periode akuntansi ditutup/terkunci,
 * baris DILEWATI (status tetap `scheduled`, alasan dicatat di skip_reason) dan dilaporkan; run berikutnya mencoba lagi.
 */
final class DepreciationRunner
{
    public function __construct(
        private readonly JournalPoster $poster,
        private readonly AssetAccounts $accounts,
        private readonly Auditor $auditor,
    ) {}

    /**
     * @return array{assets: int, posted: int, skipped: int, details: list<array{asset_id: string, asset: string, period_no: int, period_end: string, reason: string}>}
     */
    public function run(?string $householdId, string $asOf, ?string $userId = null): array
    {
        $rows = DepreciationSchedule::query()
            ->join('assets', 'assets.id', '=', 'depreciation_schedules.asset_id')
            ->where('depreciation_schedules.status', DepreciationSchedule::SCHEDULED)
            ->where('depreciation_schedules.period_end', '<=', $asOf)
            ->where('assets.status', Asset::ACTIVE)
            ->when($householdId !== null, fn ($q) => $q->where('depreciation_schedules.household_id', $householdId))
            ->orderBy('depreciation_schedules.household_id')->orderBy('depreciation_schedules.asset_id')->orderBy('depreciation_schedules.period_no')
            ->get(['depreciation_schedules.id', 'depreciation_schedules.household_id', 'depreciation_schedules.asset_id', 'depreciation_schedules.period_no', 'depreciation_schedules.period_end', 'assets.name']);

        $report = ['assets' => 0, 'posted' => 0, 'skipped' => 0, 'details' => []];
        $touched = [];
        $perHousehold = [];
        foreach ($rows as $row) {
            $touched[(string) $row->asset_id] = true;
            $h = (string) $row->household_id;
            $perHousehold[$h] ??= ['posted' => 0, 'skipped' => 0];
            try {
                $result = $this->postRow((string) $row->id, $userId);
                if ($result === 'posted') {
                    $report['posted']++;
                    $perHousehold[$h]['posted']++;
                }
            } catch (DomainRuleViolation $e) {
                $this->markSkipped((string) $row->id, $e->getMessage());
                $report['skipped']++;
                $perHousehold[$h]['skipped']++;
                $report['details'][] = [
                    'asset_id' => (string) $row->asset_id, 'asset' => (string) $row->name, 'period_no' => (int) $row->period_no,
                    'period_end' => $row->period_end->format('Y-m-d'), 'reason' => $e->getMessage(),
                ];
            }
        }
        $report['assets'] = count($touched);

        foreach ($perHousehold as $h => $counts) {
            $this->auditor->record('assets.depreciation.run', $h, 'household', $h, ['as_of' => $asOf] + $counts, $userId);
        }

        return $report;
    }

    /**
     * Posting satu baris jadwal. Mengembalikan 'posted' atau 'noop' (sudah diposting/dilewati/aset tidak aktif).
     *
     * @throws DomainRuleViolation mis. periode terkunci
     */
    public function postRow(string $scheduleId, ?string $userId = null): string
    {
        return DB::transaction(function () use ($scheduleId, $userId): string {
            // Urutan kunci selalu aset → baris jadwal (sama dengan DisposalService) agar tidak terjadi deadlock.
            $assetId = DepreciationSchedule::query()->whereKey($scheduleId)->value('asset_id');
            $asset = $assetId === null ? null : Asset::query()->whereKey($assetId)->lockForUpdate()->first();
            if ($asset === null || ! $asset->isActive()) {
                return 'noop';
            }
            $row = DepreciationSchedule::query()->whereKey($scheduleId)->lockForUpdate()->first();
            if ($row === null || $row->status !== DepreciationSchedule::SCHEDULED) {
                return 'noop';
            }
            if (Decimal::isZero((string) $row->amount)) {
                $row->forceFill(['status' => DepreciationSchedule::SKIPPED, 'skip_reason' => 'Jumlah penyusutan nol'])->save();

                return 'noop';
            }

            $expense = $asset->expense_account_id;
            $accumulated = $asset->accumulated_account_id;
            if ($expense === null || $accumulated === null) {
                $ensured = $this->accounts->ensure($asset->household_id);
                $expense ??= $ensured['expense']->id;
                $accumulated ??= $ensured['accumulated']->id;
                $asset->forceFill(['expense_account_id' => $expense, 'accumulated_account_id' => $accumulated])->save();
            }

            $actor = $userId ?? $asset->created_by;
            $posted = $this->poster->post(new PostJournal(
                householdId: $asset->household_id,
                entryDate: $row->period_end->format('Y-m-d'),
                description: 'Penyusutan '.$asset->ledgerLabel().' periode '.$row->period_no,
                transactionType: 'adjustment',
                lines: [
                    new JournalLineData($expense, debit: (string) $row->amount, memo: 'Beban penyusutan '.$asset->ledgerLabel()),
                    new JournalLineData($accumulated, credit: (string) $row->amount, memo: 'Akumulasi penyusutan '.$asset->ledgerLabel()),
                ],
                userId: $actor,
                idempotencyKey: 'asset-dep:'.$row->id,
                reference: null,
                sourceType: 'asset',
                sourceId: $asset->id,
            ));

            $row->forceFill([
                'status' => DepreciationSchedule::POSTED, 'journal_entry_id' => $posted->journalEntryId,
                'posted_at' => now(), 'skip_reason' => null, 'last_attempt_at' => now(),
            ])->save();

            return 'posted';
        });
    }

    /**
     * Posting semua baris aset ini sampai tanggal tertentu (catch-up sebelum pelepasan). Gagal bila ada yang tidak dapat diposting.
     *
     * @throws DomainRuleViolation
     */
    public function postDueForAsset(Asset $asset, string $upTo, ?string $userId = null): int
    {
        $ids = DepreciationSchedule::query()->where('asset_id', $asset->id)->where('status', DepreciationSchedule::SCHEDULED)
            ->where('period_end', '<=', $upTo)->orderBy('period_no')->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            try {
                if ($this->postRow((string) $id, $userId) === 'posted') {
                    $count++;
                }
            } catch (DomainRuleViolation $e) {
                throw new DomainRuleViolation('Penyusutan yang jatuh tempo belum dapat diposting: '.$e->getMessage(), $e->field);
            }
        }

        return $count;
    }

    private function markSkipped(string $scheduleId, string $reason): void
    {
        DepreciationSchedule::query()->whereKey($scheduleId)->where('status', DepreciationSchedule::SCHEDULED)
            ->update(['skip_reason' => mb_substr($reason, 0, 250), 'last_attempt_at' => now(), 'updated_at' => now()]);
    }
}
