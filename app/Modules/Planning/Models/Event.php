<?php

declare(strict_types=1);

namespace App\Modules\Planning\Models;

use App\Modules\Planning\Domain\RecurrenceRule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $household_id
 * @property string $calendar_id
 * @property string $kind
 * @property string $title
 * @property string|null $description
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property bool $all_day
 * @property string $timezone
 * @property string|null $location
 * @property string|null $category
 * @property string $priority
 * @property string $status
 * @property CarbonImmutable|null $completed_at
 * @property string|null $recurrence_rule
 * @property array<int, string>|null $exception_dates
 * @property bool $visible_to_children
 * @property string|null $responsible_person_id
 * @property string|null $external_id
 * @property string|null $activity_id
 * @property string|null $created_by_user_id
 */
class Event extends Model
{
    use HasUuids;

    protected $table = 'events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'overdue_notified_at' => 'immutable_datetime',
            'all_day' => 'boolean',
            'visible_to_children' => 'boolean',
            'exception_dates' => 'array',
        ];
    }

    /** @return BelongsTo<Calendar, $this> */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class, 'calendar_id');
    }

    /** @return HasMany<EventParticipant, $this> */
    public function participants(): HasMany
    {
        return $this->hasMany(EventParticipant::class, 'event_id');
    }

    /** @return HasMany<Reminder, $this> */
    public function reminders(): HasMany
    {
        return $this->hasMany(Reminder::class, 'event_id');
    }

    public function rule(): ?RecurrenceRule
    {
        return $this->recurrence_rule === null || $this->recurrence_rule === '' ? null : RecurrenceRule::parse($this->recurrence_rule);
    }

    public function isTask(): bool
    {
        return $this->kind === 'task';
    }
}
