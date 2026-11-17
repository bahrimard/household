<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Accounting\Contracts\TransactionReader;
use App\Modules\Assets\Domain\Money;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\MaintenanceRecord;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/** Riwayat pemeliharaan aset. Biaya opsional ditautkan ke transaksi pengeluaran yang sudah ada di Accounting (tidak membuat jurnal baru). */
final class MaintenanceService
{
    public function __construct(
        private readonly TransactionReader $transactions,
        private readonly Auditor $auditor,
    ) {}

    /**
     * @param  array<string, mixed>  $data  performed_on, description, cost?, vendor?, next_due_on?, transaction_id?
     *
     * @throws DomainRuleViolation
     */
    public function add(string $householdId, string $userId, string $assetId, array $data): MaintenanceRecord
    {
        $performed = $this->date($data['performed_on'] ?? null, 'performed_on');
        $due = ($data['next_due_on'] ?? '') !== '' ? $this->date($data['next_due_on'], 'next_due_on') : null;
        $description = trim((string) ($data['description'] ?? ''));
        if ($description === '' || mb_strlen($description) > 500) {
            throw new DomainRuleViolation('Deskripsi wajib diisi (maksimal 500 karakter).', 'description');
        }
        $vendor = trim((string) ($data['vendor'] ?? ''));
        if (mb_strlen($vendor) > 150) {
            throw new DomainRuleViolation('Vendor maksimal 150 karakter.', 'vendor');
        }
        $cost = ($data['cost'] ?? '') !== '' ? Money::parse($data['cost'], 'cost') : null;

        return DB::transaction(function () use ($householdId, $userId, $assetId, $performed, $due, $description, $vendor, $cost, $data) {
            $asset = Asset::query()->where('household_id', $householdId)->whereKey($assetId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Aset tidak ditemukan.');

            $transactionId = null;
            if (($data['transaction_id'] ?? '') !== '') {
                $view = $this->transactions->find($householdId, (string) $data['transaction_id'])
                    ?? throw new DomainRuleViolation('Transaksi biaya tidak ditemukan pada rumah tangga ini.', 'transaction_id');
                if ($view->status !== 'posted' || $view->type !== 'expense') {
                    throw new DomainRuleViolation('Hanya transaksi pengeluaran yang sudah diposting yang dapat ditautkan sebagai biaya pemeliharaan.', 'transaction_id');
                }
                $transactionId = $view->id;
                $cost ??= Decimal::normalize($view->amount);
            }

            $record = MaintenanceRecord::query()->create([
                'asset_id' => $asset->id, 'household_id' => $householdId, 'performed_on' => $performed, 'description' => $description,
                'cost' => $cost ?? '0.0000', 'vendor' => $vendor === '' ? null : $vendor, 'next_due_on' => $due,
                'transaction_id' => $transactionId, 'created_by' => $userId,
            ]);
            $this->auditor->record('assets.maintenance.recorded', $householdId, 'asset', $asset->id, ['cost' => $record->cost, 'performed_on' => $performed, 'linked' => $transactionId !== null], $userId);

            return $record;
        });
    }

    public function totalCost(string $assetId): string
    {
        $sum = MaintenanceRecord::query()->where('asset_id', $assetId)->sum('cost');

        return Decimal::normalize((string) ($sum ?: '0'));
    }

    private function date(mixed $value, string $field): string
    {
        $text = is_string($value) ? $value : '';
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if ($d === false || $d->format('Y-m-d') !== $text) {
            throw new DomainRuleViolation('Tanggal harus berformat Y-m-d.', $field);
        }

        return $text;
    }
}
