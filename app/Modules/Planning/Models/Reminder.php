<?php

declare(strict_types=1);

namespace App\Modules\Planning\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $household_id
 * @property string|null $event_id
 * @property string $user_id
 * @property string|null $title
 * @property int|null $offset_minutes
 * @property CarbonImmutable|null $remind_at
 * @property string $channel
 * @property string $status
 * @property CarbonImmutable|null $last_occurrence_at
 */
class Reminder extends Model
{
    use HasUuids;

    protected $table = 'reminders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'remind_at' => 'immutable_datetime',
            'last_occurrence_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
            'offset_minutes' => 'integer',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }
}
