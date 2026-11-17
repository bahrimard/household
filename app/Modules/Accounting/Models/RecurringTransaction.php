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
 * @property string $type
 * @property string $amount
 * @property string $currency
 * @property ?string $from_account_id
 * @property ?string $to_account_id
 * @property ?string $category_account_id
 * @property ?string $person_id
 * @property ?string $counterparty_id
 * @property string $description
 * @property string $frequency
 * @property int $interval_n
 * @property bool $auto_post
 * @property bool $is_active
 * @property string $created_by
 * @property ?Carbon $start_date
 * @property ?Carbon $end_date
 * @property ?Carbon $next_run_on
 * @property ?Carbon $last_run_on
 * @property int $runs_count
 */
class RecurringTransaction extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'next_run_on' => 'date:Y-m-d', 'last_run_on' => 'date:Y-m-d',
            'auto_post' => 'boolean', 'is_active' => 'boolean', 'interval_n' => 'integer', 'runs_count' => 'integer',
        ];
    }
}
