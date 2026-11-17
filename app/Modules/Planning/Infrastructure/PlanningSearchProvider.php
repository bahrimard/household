<?php

declare(strict_types=1);

namespace App\Modules\Planning\Infrastructure;

use App\Modules\Planning\Application\CalendarAccess;
use App\Modules\Planning\Application\TimeFormat;
use App\Modules\Planning\Models\Event;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\SearchResult;

/** Pencarian acara/tugas: hanya yang terlihat oleh pengguna di rumah tangga aktif. */
final class PlanningSearchProvider implements SearchProvider
{
    public function __construct(private readonly CalendarAccess $access) {}

    public function search(string $userId, string $householdId, string $query, int $limit = 10): array
    {
        $query = trim($query);
        if ($query === '' || ! $this->access->canView($userId, $householdId)) {
            return [];
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $query).'%';

        return $this->access->visibleEvents($userId, $householdId)
            ->where(fn ($q) => $q->where('events.title', 'ilike', $like)->orWhere('events.location', 'ilike', $like))
            ->orderByDesc('events.starts_at')->limit(max(1, $limit))->get()
            ->map(fn (Event $e) => new SearchResult(
                $e->kind === 'task' ? 'Tugas' : 'Acara',
                $e->title,
                TimeFormat::when($e->starts_at, $e->timezone, $e->all_day),
                route('calendar.events.show', $e->id),
            ))->all();
    }
}
