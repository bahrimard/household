<?php

declare(strict_types=1);

namespace App\Modules\Assets\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $asset_id
 * @property string $household_id
 * @property CarbonImmutable $performed_on
 * @property string $description
 * @property string $cost
 * @property ?string $vendor
 * @property ?CarbonImmutable $next_due_on
 * @property ?string $transaction_id
 * @property string $created_by
 */
class MaintenanceRecord extends Model
{
    use HasUuids;

    protected $table = 'asset_maintenance_records';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['performed_on' => 'immutable_date:Y-m-d', 'next_due_on' => 'immutable_date:Y-m-d'];
    }
}
