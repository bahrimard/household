<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $household_id
 * @property string $account_id
 * @property string $period_type
 * @property string $amount
 */
class Budget extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['period_start' => 'date:Y-m-d'];
    }
}
