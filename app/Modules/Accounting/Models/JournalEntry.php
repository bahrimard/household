<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Immutable: trigger database menolak UPDATE/DELETE.
 *
 * @property string $id
 * @property string $household_id
 * @property string $transaction_id
 * @property string $description
 * @property ?string $reversal_of_id
 * @property Carbon $entry_date
 */
class JournalEntry extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('line_no');
    }
}
