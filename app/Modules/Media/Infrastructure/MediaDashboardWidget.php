<?php

declare(strict_types=1);

namespace App\Modules\Media\Infrastructure;

use App\Modules\Media\Application\ActivityService;
use App\Modules\Media\Application\MediaAccess;
use App\Shared\Support\DashboardWidget;

/** Widget dasbor: aktivitas terbaru dan jumlah media. Memeriksa izin sendiri. */
final class MediaDashboardWidget implements DashboardWidget
{
    public function __construct(
        private readonly ActivityService $activities,
        private readonly MediaAccess $media,
    ) {}

    public function order(): int
    {
        return 30;
    }

    public function render(string $householdId, string $userId): ?string
    {
        $canActivities = $this->activities->canView($userId, $householdId);
        $canMedia = $this->media->canViewGallery($userId, $householdId);
        if (! $canActivities && ! $canMedia) {
            return null;
        }

        return view('media::widgets.recent', [
            'activities' => $canActivities ? $this->activities->visibleQuery($userId, $householdId)->orderByDesc('starts_on')->limit(4)->get() : collect(),
            'mediaCount' => $canMedia ? $this->media->visibleQuery($userId, $householdId)->count() : null,
            'canActivities' => $canActivities,
        ])->render();
    }
}
