<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $household_id
 * @property string $account_id
 * @property string $statement_balance
 * @property string $status
 * @property ?string $cleared_balance
 * @property Carbon $statement_date
 */
class Reconciliation extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['statement_date' => 'date:Y-m-d', 'completed_at' => 'datetime'];
    }
}
