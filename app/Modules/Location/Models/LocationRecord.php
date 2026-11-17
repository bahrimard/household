<?php

declare(strict_types=1);

namespace App\Modules\Location\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Titik lokasi. latitude/longitude tersimpan sebagai ciphertext (cast `encrypted`).
 *
 * @property string $id
 * @property string $user_id
 * @property string $household_id
 * @property string $latitude
 * @property string $longitude
 */
class LocationRecord extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $hidden = ['latitude', 'longitude'];

    protected function casts(): array
    {
        return [
            'latitude' => 'encrypted',
            'longitude' => 'encrypted',
            'accuracy_m' => 'float',
            'speed_mps' => 'float',
            'battery_pct' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }
}
