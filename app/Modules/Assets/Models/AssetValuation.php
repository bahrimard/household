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
 * @property CarbonImmutable $valued_on
 * @property string $type
 * @property string $amount
 * @property ?string $source
 * @property ?string $notes
 * @property string $created_by
 */
class AssetValuation extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['valued_on' => 'immutable_date:Y-m-d'];
    }
}
