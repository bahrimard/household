<?php

declare(strict_types=1);

namespace App\Modules\Media\Infrastructure;

use App\Modules\Media\Application\ActivityService;
use App\Modules\Media\Contracts\ActivityDirectory;
use App\Modules\Media\Data\ActivityView;
use App\Modules\Media\Models\ActivityRecord;

final class DbActivityDirectory implements ActivityDirectory
{
    public function __construct(private readonly ActivityService $activities) {}

    public function forHousehold(string $userId, string $householdId): array
    {
        return $this->activities->visibleQuery($userId, $householdId)->orderByDesc('starts_on')->limit(500)->get()
            ->map(fn (ActivityRecord $a) => $this->view($a))->all();
    }

    public function find(string $userId, string $householdId, string $activityId): ?ActivityView
    {
        $a = $this->activities->find($userId, $householdId, $activityId);

        return $a === null ? null : $this->view($a);
    }

    private function view(ActivityRecord $a): ActivityView
    {
        return new ActivityView($a->id, $a->household_id, $a->title, $a->kind, $a->starts_on->format('Y-m-d'), $a->ends_on?->format('Y-m-d'), $a->status);
    }
}
