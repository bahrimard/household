<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $household_id
 * @property string $name
 * @property string $status
 * @property Carbon $start_date
 * @property Carbon $end_date
 */
class AccountingPeriod extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'closed_at' => 'datetime', 'locked_at' => 'datetime'];
    }
}
