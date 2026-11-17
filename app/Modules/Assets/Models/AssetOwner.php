<?php

declare(strict_types=1);

namespace App\Modules\Assets\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $asset_id
 * @property string $person_id
 * @property string $ownership_percent
 */
class AssetOwner extends Model
{
    use HasUuids;

    protected $guarded = [];
}
