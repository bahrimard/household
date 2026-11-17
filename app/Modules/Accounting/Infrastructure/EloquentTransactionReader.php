<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Infrastructure;

use App\Modules\Accounting\Contracts\TransactionReader;
use App\Modules\Accounting\Data\TransactionView;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Transaction;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

final class EloquentTransactionReader implements TransactionReader
{
    public function __construct(private readonly Auditor $auditor) {}

    public function find(string $householdId, string $transactionId): ?TransactionView
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $transactionId) !== 1) {
            return null;
        }
        $t = Transaction::query()->where('household_id', $householdId)->whereKey($transactionId)->first();
        if ($t === null) {
            return null;
        }
        $entryId = JournalEntry::query()->where('transaction_id', $t->id)->whereNull('reversal_of_id')->value('id');

        return new TransactionView(
            $t->id, $t->household_id, $t->type, $t->status, $t->occurred_on->format('Y-m-d'), $t->description,
            (string) $t->amount, trim($t->currency), $t->from_account_id, $t->to_account_id, $t->category_account_id,
            $entryId !== null ? (string) $entryId : null, $t->asset_id,
        );
    }

    public function unlinkedAssetPurchases(string $householdId, int $limit = 50): array
    {
        return Transaction::query()
            ->where('household_id', $householdId)
            ->where('type', 'purchase')
            ->where('status', Transaction::POSTED)
            ->whereNull('asset_id')
            ->orderByDesc('occurred_on')->orderByDesc('created_at')
            ->limit(max(1, min($limit, 200)))
            ->pluck('id')
            ->map(fn ($id) => $this->find($householdId, (string) $id))
            ->filter()
            ->values()
            ->all();
    }

    public function linkAsset(string $householdId, string $transactionId, string $assetId): void
    {
        DB::transaction(function () use ($householdId, $transactionId, $assetId) {
            $t = Transaction::query()->where('household_id', $householdId)->whereKey($transactionId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Transaksi tidak ditemukan.');
            if ($t->status !== Transaction::POSTED) {
                throw new DomainRuleViolation('Hanya transaksi yang sudah diposting yang dapat ditautkan ke aset.');
            }
            if ($t->asset_id !== null && $t->asset_id !== $assetId) {
                throw new DomainRuleViolation('Transaksi sudah ditautkan ke aset lain.');
            }
            if ($t->asset_id === null) {
                $t->forceFill(['asset_id' => $assetId])->save();
                $this->auditor->record('finance.transaction.asset_linked', $householdId, 'transaction', $t->id, ['asset_id' => $assetId]);
            }
        });
    }
}
