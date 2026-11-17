<?php

declare(strict_types=1);

namespace App\Modules\Planning\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $household_id
 * @property string|null $owner_user_id
 * @property string $name
 * @property string $color
 * @property string $visibility
 * @property bool $is_default
 */
class Calendar extends Model
{
    use HasUuids;

    protected $table = 'calendars';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    /** @return HasMany<Event, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class, 'calendar_id');
    }

    public function isPersonal(): bool
    {
        return $this->owner_user_id !== null;
    }
}
