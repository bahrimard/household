<?php

declare(strict_types=1);

namespace App\Modules\Location\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $household_id
 * @property string $user_id
 * @property string $kind
 * @property string $status
 * @property ?string $latitude
 * @property ?string $longitude
 * @property ?string $message
 */
class EmergencyIncident extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['latitude', 'longitude', 'message'];

    protected function casts(): array
    {
        return [
            'latitude' => 'encrypted',
            'longitude' => 'encrypted',
            'message' => 'encrypted',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
            'scrubbed_at' => 'datetime',
        ];
    }
}
