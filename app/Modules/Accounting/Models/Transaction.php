<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $household_id
 * @property string $type
 * @property string $status
 * @property string $description
 * @property string $amount
 * @property string $currency
 * @property ?string $from_account_id
 * @property ?string $to_account_id
 * @property ?string $category_account_id
 * @property ?string $person_id
 * @property ?string $counterparty_id
 * @property bool $is_advanced
 * @property string $created_by
 * @property ?string $approved_by
 * @property ?string $asset_id
 * @property ?string $reversal_journal_entry_id
 * @property ?string $idempotency_key
 * @property ?string $import_batch_id
 * @property ?string $recurring_id
 * @property ?string $activity_id
 * @property ?string $void_reason
 * @property Carbon $occurred_on
 */
class Transaction extends Model
{
    use HasUuids;

    public const DRAFT = 'draft';

    public const PENDING = 'pending';

    public const POSTED = 'posted';

    public const VOIDED = 'voided';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date:Y-m-d', 'is_advanced' => 'boolean',
            'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'posted_at' => 'datetime', 'voided_at' => 'datetime',
        ];
    }

    /** @return HasMany<TransactionLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(TransactionLine::class)->orderBy('position');
    }
}
