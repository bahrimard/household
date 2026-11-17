<?php

declare(strict_types=1);

namespace App\Modules\Planning\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Planning\Models\Calendar;
use App\Modules\Planning\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Aturan akses kalender. Izin peran lewat Authorizer; di atasnya berlaku keterlihatan per acara:
 *  - kalender pribadi (private): hanya pemilik, pembuat, peserta, atau penanggung jawab acara;
 *  - kalender keluarga: semua anggota ber-izin calendar.view, kecuali anak (child) yang hanya melihat acara
 *    yang ia ikuti/tanggung jawabi atau yang ditandai "tampil ke anak".
 * Resource di rumah tangga lain tidak pernah terlihat (selalu dibatasi household_id).
 */
final class CalendarAccess
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly MembershipLookup $memberships,
    ) {}

    public function role(string $userId, string $householdId): ?string
    {
        return $this->memberships->roleKeyFor($userId, $householdId);
    }

    public function canView(string $userId, string $householdId): bool
    {
        return $this->authorizer->allows($userId, 'calendar.view', ResourceContext::household($householdId));
    }

    public function canManageCalendars(string $userId, string $householdId): bool
    {
        return $this->authorizer->allows($userId, 'calendar.manage', ResourceContext::household($householdId));
    }

    /** @return Builder<Event> */
    public function visibleEvents(string $userId, string $householdId): Builder
    {
        $personId = $this->memberships->personIdForUser($userId);
        $isChild = $this->role($userId, $householdId) === 'child';

        return Event::query()->where('events.household_id', $householdId)->where(function (Builder $q) use ($userId, $personId, $isChild) {
            $q->where('events.created_by_user_id', $userId)
                ->orWhereIn('events.calendar_id', Calendar::query()->select('id')->where('owner_user_id', $userId));

            if ($personId !== null) {
                $q->orWhere('events.responsible_person_id', $personId)
                    ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))->from('event_participants as ep')
                        ->whereColumn('ep.event_id', 'events.id')->where('ep.person_id', $personId));
            }

            $q->orWhere(function (Builder $w) use ($isChild) {
                $w->whereIn('events.calendar_id', Calendar::query()->select('id')->where('visibility', 'household'));
                if ($isChild) {
                    $w->where('events.visible_to_children', true);
                }
            });
        });
    }

    public function find(string $userId, string $householdId, string $eventId): ?Event
    {
        if (! $this->canView($userId, $householdId)) {
            return null;
        }

        return $this->visibleEvents($userId, $householdId)->where('events.id', $eventId)->first();
    }

    /** Dapat mengubah/menghapus acara: izin calendar.manage dan (pembuat | pemilik kalender pribadi | owner/admin untuk kalender keluarga). */
    public function canManageEvent(string $userId, Event $event): bool
    {
        if (! $this->canManageCalendars($userId, $event->household_id)) {
            return false;
        }
        $calendar = $event->calendar;
        if ($event->created_by_user_id === $userId || ($calendar !== null && $calendar->owner_user_id === $userId)) {
            return true;
        }

        return $calendar !== null && $calendar->owner_user_id === null && in_array($this->role($userId, $event->household_id), ['owner', 'admin'], true);
    }

    public function canCompleteTask(string $userId, Event $event): bool
    {
        if ($this->canManageEvent($userId, $event)) {
            return true;
        }
        $personId = $this->memberships->personIdForUser($userId);

        return $personId !== null && $event->responsible_person_id === $personId;
    }

    /** Boleh membuat acara pada kalender ini. */
    public function canUseCalendar(string $userId, Calendar $calendar): bool
    {
        if (! $this->canManageCalendars($userId, $calendar->household_id)) {
            return false;
        }

        return $calendar->owner_user_id === null || $calendar->owner_user_id === $userId;
    }

    /**
     * Kalender yang terlihat: milik rumah tangga, milik sendiri, atau pribadi orang lain yang dibuka untuk rumah tangga.
     *
     * @return Builder<Calendar>
     */
    public function visibleCalendars(string $userId, string $householdId): Builder
    {
        return Calendar::query()->where('household_id', $householdId)
            ->where(fn (Builder $q) => $q->whereNull('owner_user_id')->orWhere('owner_user_id', $userId)->orWhere('visibility', 'household'));
    }
}
