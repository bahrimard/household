<?php

declare(strict_types=1);

namespace App\Modules\Planning\Infrastructure;

use App\Modules\Planning\Application\CalendarAccess;
use App\Modules\Planning\Contracts\EventDirectory;
use App\Modules\Planning\Data\EventSummary;
use App\Modules\Planning\Models\Event;

final class DbEventDirectory implements EventDirectory
{
    public function __construct(private readonly CalendarAccess $access) {}

    public function linkable(string $userId, string $householdId, int $limit = 100): array
    {
        if (! $this->access->canView($userId, $householdId)) {
            return [];
        }

        return $this->access->visibleEvents($userId, $householdId)->whereIn('events.kind', ['event', 'agenda'])
            ->orderByDesc('events.starts_at')->limit(max(1, min($limit, 500)))->get()
            ->map(fn (Event $e) => $this->summary($e))->all();
    }

    public function find(string $userId, string $householdId, string $eventId): ?EventSummary
    {
        $event = $this->access->find($userId, $householdId, $eventId);

        return $event === null ? null : $this->summary($event);
    }

    public function linkActivity(string $householdId, string $eventId, ?string $activityId): void
    {
        Event::query()->where('household_id', $householdId)->whereKey($eventId)->update(['activity_id' => $activityId, 'updated_at' => now()]);
    }

    private function summary(Event $e): EventSummary
    {
        return new EventSummary($e->id, $e->title, $e->kind, $e->starts_at, $e->ends_at, $e->all_day, $e->location);
    }
}
