<?php

declare(strict_types=1);

namespace App\Modules\Planning\Infrastructure;

use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Planning\Application\CalendarAccess;
use App\Modules\Planning\Application\CalendarBoard;
use App\Modules\Planning\Application\NotificationService;
use App\Modules\Planning\Models\AppNotification;
use App\Shared\Support\DashboardWidget;
use Carbon\CarbonImmutable;

/** Widget dasbor: agenda 7 hari ke depan, tugas terlambat, dan lencana notifikasi belum dibaca. */
final class PlanningDashboardWidget implements DashboardWidget
{
    public function __construct(
        private readonly CalendarAccess $access,
        private readonly CalendarBoard $board,
        private readonly NotificationService $notifications,
        private readonly UserDirectory $users,
    ) {}

    public function order(): int
    {
        return 20;
    }

    public function render(string $householdId, string $userId): ?string
    {
        $unread = $this->notifications->unreadCount($userId);
        $canSeeCalendar = $this->access->canView($userId, $householdId);
        if (! $canSeeCalendar && $unread === 0) {
            return null;
        }

        $tz = $this->users->find($userId)->timezone ?? 'Asia/Jakarta';
        $now = CarbonImmutable::now('UTC');
        $upcoming = $canSeeCalendar
            ? array_slice(array_values(array_filter(
                $this->board->occurrences($userId, $householdId, $now, $now->addDays(7)),
                fn (array $o) => ! $o['done'] && $o['event']->status !== 'cancelled',
            )), 0, 6)
            : [];

        $recent = AppNotification::query()->where('user_id', $userId)->whereNull('read_at')->latest('created_at')->limit(3)->get();

        return view('planning::widgets.agenda', [
            'upcoming' => $upcoming, 'unread' => $unread, 'recent' => $recent, 'tz' => $tz, 'canSeeCalendar' => $canSeeCalendar,
        ])->render();
    }
}
