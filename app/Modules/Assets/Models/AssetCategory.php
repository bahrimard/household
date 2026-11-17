<?php

declare(strict_types=1);

namespace App\Modules\Assets\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property ?string $household_id
 * @property string $key
 * @property string $name
 * @property int $default_useful_life_months
 * @property string $default_method
 * @property string $salvage_percent
 * @property bool $is_depreciable
 * @property string $default_asset_account_code
 * @property string $market_decay_percent
 * @property int $sort_order
 * @property bool $is_active
 */
class AssetCategory extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_depreciable' => 'boolean', 'is_active' => 'boolean', 'default_useful_life_months' => 'integer', 'sort_order' => 'integer'];
    }
}
