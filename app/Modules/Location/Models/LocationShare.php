<?php

declare(strict_types=1);

namespace App\Modules\Location\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $household_id
 * @property string $user_id
 * @property string $precision_mode
 * @property string $status
 * @property bool $save_history
 */
class LocationShare extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'save_history' => 'boolean',
            'started_at' => 'datetime',
            'stopped_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function isLive(): bool
    {
        return $this->status === 'active' && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
