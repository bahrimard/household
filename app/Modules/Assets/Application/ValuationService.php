<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Assets\Domain\Money;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetValuation;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/** Valuasi aset (book | market | appraisal). Valuasi pasar/taksiran dipakai asisten harga jual; tidak pernah mengubah buku besar. */
final class ValuationService
{
    public const TYPES = ['book' => 'Nilai buku (catatan)', 'market' => 'Harga pasar', 'appraisal' => 'Taksiran / appraisal'];

    public function __construct(private readonly Auditor $auditor) {}

    /**
     * @param  array<string, mixed>  $data  valued_on, type, amount, source?, notes?
     *
     * @throws DomainRuleViolation
     */
    public function add(string $householdId, string $userId, string $assetId, array $data): AssetValuation
    {
        $type = (string) ($data['type'] ?? '');
        if (! isset(self::TYPES[$type])) {
            throw new DomainRuleViolation('Jenis valuasi harus book, market, atau appraisal.', 'type');
        }
        $amount = Money::parse($data['amount'] ?? null, 'amount');
        $date = (string) ($data['valued_on'] ?? '');
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new DomainRuleViolation('Tanggal valuasi harus berformat Y-m-d.', 'valued_on');
        }
        $source = trim((string) ($data['source'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));
        if (mb_strlen($source) > 150 || mb_strlen($notes) > 5000) {
            throw new DomainRuleViolation('Sumber maksimal 150 karakter dan catatan maksimal 5000 karakter.', 'source');
        }

        return DB::transaction(function () use ($householdId, $userId, $assetId, $type, $amount, $date, $source, $notes) {
            $asset = Asset::query()->where('household_id', $householdId)->whereKey($assetId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Aset tidak ditemukan.');
            if (! $asset->isActive()) {
                throw new DomainRuleViolation('Valuasi hanya dapat dicatat untuk aset aktif.');
            }
            if ($date < $asset->acquisition_date->format('Y-m-d')) {
                throw new DomainRuleViolation('Tanggal valuasi tidak boleh sebelum tanggal perolehan.', 'valued_on');
            }
            $valuation = AssetValuation::query()->create([
                'asset_id' => $asset->id, 'household_id' => $householdId, 'valued_on' => $date, 'type' => $type, 'amount' => $amount,
                'source' => $source === '' ? null : $source, 'notes' => $notes === '' ? null : $notes, 'created_by' => $userId,
            ]);
            $this->auditor->record('assets.valuation.recorded', $householdId, 'asset', $asset->id, ['type' => $type, 'amount' => $amount, 'valued_on' => $date], $userId);

            return $valuation;
        });
    }

    /** Valuasi pasar/taksiran terbaru pada atau sebelum $asOf. */
    public function latestMarket(string $assetId, ?string $asOf = null): ?AssetValuation
    {
        return AssetValuation::query()->where('asset_id', $assetId)->whereIn('type', ['market', 'appraisal'])
            ->when($asOf !== null, fn ($q) => $q->where('valued_on', '<=', $asOf))
            ->orderByDesc('valued_on')->orderByDesc('created_at')->first();
    }
}
