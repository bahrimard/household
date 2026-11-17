<?php

declare(strict_types=1);

namespace App\Modules\Assets\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $household_id
 * @property string $name
 * @property string $category_id
 * @property ?string $description
 * @property ?string $serial_number
 * @property ?string $location
 * @property string $condition
 * @property ?CarbonImmutable $warranty_until
 * @property CarbonImmutable $acquisition_date
 * @property string $acquisition_cost
 * @property string $currency
 * @property string $salvage_value
 * @property bool $is_depreciable
 * @property int $useful_life_months
 * @property string $depreciation_method
 * @property ?string $declining_factor
 * @property CarbonImmutable $depreciation_start
 * @property string $status
 * @property string $classification
 * @property string $asset_account_id
 * @property ?string $accumulated_account_id
 * @property ?string $expense_account_id
 * @property ?string $acquisition_transaction_id
 * @property ?string $acquisition_journal_entry_id
 * @property ?string $idempotency_key
 * @property ?string $notes
 * @property string $created_by
 */
class Asset extends Model
{
    use HasUuids;

    public const ACTIVE = 'active';

    public const SOLD = 'sold';

    public const DISPOSED = 'disposed';

    public const WRITTEN_OFF = 'written_off';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'acquisition_date' => 'immutable_date:Y-m-d',
            'depreciation_start' => 'immutable_date:Y-m-d',
            'warranty_until' => 'immutable_date:Y-m-d',
            'is_depreciable' => 'boolean',
            'useful_life_months' => 'integer',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /**
     * Label yang boleh masuk buku besar dan audit. Buku besar terlihat oleh semua pemegang izin keuangan, jadi nama aset
     * privat tidak boleh ikut tertulis (jurnal immutable, tidak dapat disunting kemudian).
     */
    public function ledgerLabel(): string
    {
        return $this->classification === 'private' ? 'aset privat '.substr($this->id, -8) : $this->name;
    }

    /** @return BelongsTo<AssetCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'category_id');
    }

    /** @return HasMany<AssetOwner, $this> */
    public function owners(): HasMany
    {
        return $this->hasMany(AssetOwner::class, 'asset_id');
    }

    /** @return HasMany<DepreciationSchedule, $this> */
    public function schedule(): HasMany
    {
        return $this->hasMany(DepreciationSchedule::class, 'asset_id')->orderBy('period_no');
    }
}
