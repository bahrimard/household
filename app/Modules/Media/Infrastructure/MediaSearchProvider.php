<?php

declare(strict_types=1);

namespace App\Modules\Media\Infrastructure;

use App\Modules\Media\Application\ActivityService;
use App\Modules\Media\Application\MediaAccess;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\SearchResult;

/** Pencarian media dan aktivitas: hanya yang boleh dilihat pengguna (media privat milik orang lain tidak pernah muncul). */
final class MediaSearchProvider implements SearchProvider
{
    public function __construct(
        private readonly MediaAccess $access,
        private readonly ActivityService $activities,
    ) {}

    public function search(string $userId, string $householdId, string $query, int $limit = 10): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $query).'%';
        $results = [];

        foreach ($this->access->visibleQuery($userId, $householdId)->where(fn ($q) => $q->where('media_assets.original_name', 'ilike', $like)->orWhere('media_assets.caption', 'ilike', $like))
            ->orderByDesc('media_assets.created_at')->limit(max(1, $limit))->get() as $asset) {
            /** @var MediaAsset $asset */
            if ($this->access->canView($userId, $asset)) {
                $results[] = new SearchResult('Media', $asset->original_name, $asset->caption, route('gallery.show', $asset->id));
            }
        }

        foreach ($this->activities->visibleQuery($userId, $householdId)->where(fn ($q) => $q->where('activity_records.title', 'ilike', $like)->orWhere('activity_records.description', 'ilike', $like))
            ->orderByDesc('starts_on')->limit(max(1, $limit))->get() as $activity) {
            /** @var ActivityRecord $activity */
            $results[] = new SearchResult('Aktivitas', $activity->title, ActivityRecord::KINDS[$activity->kind] ?? null, route('activities.show', $activity->id));
        }

        return array_slice($results, 0, max(1, $limit));
    }
}
