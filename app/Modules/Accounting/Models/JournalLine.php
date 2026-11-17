<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Immutable: trigger database menolak UPDATE/DELETE.
 *
 * @property string $id
 * @property string $journal_entry_id
 * @property string $account_id
 * @property string $debit
 * @property string $credit
 * @property ?string $memo
 * @property ?string $person_id
 */
class JournalLine extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }
}
