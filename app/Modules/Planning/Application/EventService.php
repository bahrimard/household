<?php

declare(strict_types=1);

namespace App\Modules\Planning\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Planning\Contracts\Notifier;
use App\Modules\Planning\Domain\RecurrenceRule;
use App\Modules\Planning\Models\Calendar;
use App\Modules\Planning\Models\Event;
use App\Modules\Planning\Models\EventParticipant;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Use case acara, tugas, dan agenda (PRD §11): buat, ubah, hapus, peserta + RSVP, centang tugas, pengecualian pengulangan.
 * Otorisasi dicek lagi di sini (pertahanan berlapis) selain di controller.
 */
final class EventService
{
    public function __construct(
        private readonly CalendarAccess $access,
        private readonly CalendarProvisioner $calendars,
        private readonly MembershipLookup $memberships,
        private readonly PersonDirectory $people,
        private readonly UserDirectory $users,
        private readonly Notifier $notifier,
        private readonly Auditor $auditor,
    ) {}

    /**
     * @param  array<string, mixed>  $input  kunci: calendar_id, kind, title, description, starts_at, ends_at, all_day, timezone,
     *                                       location, category, priority, participants[], responsible_person_id, visible_to_children
     */
    public function create(string $userId, string $householdId, array $input, ?RecurrenceRule $rule = null): Event
    {
        $calendar = $this->resolveCalendar($userId, $householdId, $input['calendar_id'] ?? null);
        $participants = $this->validPersons($householdId, (array) ($input['participants'] ?? []));
        $responsible = $this->validResponsible($householdId, $input['responsible_person_id'] ?? null);

        return DB::transaction(function () use ($userId, $householdId, $input, $rule, $calendar, $participants, $responsible) {
            $attrs = $this->attributes($input, $householdId);
            $event = Event::query()->create($attrs + [
                'household_id' => $householdId,
                'calendar_id' => $calendar->id,
                'recurrence_rule' => $rule?->toString(),
                'responsible_person_id' => $responsible,
                'created_by_user_id' => $userId,
            ]);

            foreach ($participants as $personId) {
                EventParticipant::query()->create(['event_id' => $event->id, 'person_id' => $personId, 'rsvp' => 'pending']);
            }

            $this->auditor->record('planning.event_created', $householdId, 'event', $event->id, ['kind' => $event->kind, 'recurring' => $rule !== null, 'participants' => count($participants)], $userId);
            $this->notifyInvited($event, $participants, $userId);

            return $event;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(string $userId, Event $event, array $input, ?RecurrenceRule $rule = null): Event
    {
        $this->assertCanManage($userId, $event);
        $householdId = $event->household_id;
        $participants = $this->validPersons($householdId, (array) ($input['participants'] ?? []));
        $responsible = $this->validResponsible($householdId, $input['responsible_person_id'] ?? null);

        $calendarId = $event->calendar_id;
        if (isset($input['calendar_id']) && $input['calendar_id'] !== $event->calendar_id) {
            $calendarId = $this->resolveCalendar($userId, $householdId, (string) $input['calendar_id'])->id;
        }

        return DB::transaction(function () use ($userId, $event, $input, $rule, $participants, $responsible, $calendarId, $householdId) {
            $beforeStart = $event->starts_at;
            $beforeEnd = $event->ends_at;
            $beforeLocation = $event->location;

            $event->fill($this->attributes($input, $householdId) + [
                'calendar_id' => $calendarId,
                'recurrence_rule' => $rule?->toString(),
                'responsible_person_id' => $responsible,
            ])->save();

            $existing = EventParticipant::query()->where('event_id', $event->id)->pluck('person_id')->map(fn ($v) => (string) $v)->all();
            $added = array_values(array_diff($participants, $existing));
            $removed = array_values(array_diff($existing, $participants));
            if ($removed !== []) {
                EventParticipant::query()->where('event_id', $event->id)->whereIn('person_id', $removed)->delete();
            }
            foreach ($added as $personId) {
                EventParticipant::query()->create(['event_id' => $event->id, 'person_id' => $personId, 'rsvp' => 'pending']);
            }

            $this->auditor->record('planning.event_updated', $householdId, 'event', $event->id, ['kind' => $event->kind, 'participants' => count($participants)], $userId);
            $this->notifyInvited($event, $added, $userId);

            $changed = ! $beforeStart->equalTo($event->starts_at)
                || ($beforeEnd?->getTimestamp() !== $event->ends_at?->getTimestamp())
                || $beforeLocation !== $event->location;
            if ($changed) {
                $this->notifyParticipants($event, array_values(array_diff($participants, $added)), $userId, 'planning.event_updated', 'Acara diubah');
            }

            return $event->refresh();
        });
    }

    public function delete(string $userId, Event $event): void
    {
        $this->assertCanManage($userId, $event);

        DB::transaction(function () use ($userId, $event) {
            $personIds = EventParticipant::query()->where('event_id', $event->id)->pluck('person_id')->map(fn ($v) => (string) $v)->all();
            $this->notifyParticipants($event, $personIds, $userId, 'planning.event_cancelled', 'Acara dibatalkan', withUrl: false);
            $this->auditor->record('planning.event_deleted', $event->household_id, 'event', $event->id, ['kind' => $event->kind], $userId);
            $event->delete();
        });
    }

    /** Kecualikan satu kemunculan (tanggal lokal) dari acara berulang. */
    public function addException(string $userId, Event $event, string $date): void
    {
        $this->assertCanManage($userId, $event);
        $this->mutateException($event, $date, true);
        $this->auditor->record('planning.event_exception_added', $event->household_id, 'event', $event->id, ['date' => $date], $userId);
    }

    public function removeException(string $userId, Event $event, string $date): void
    {
        $this->assertCanManage($userId, $event);
        $this->mutateException($event, $date, false);
        $this->auditor->record('planning.event_exception_removed', $event->household_id, 'event', $event->id, ['date' => $date], $userId);
    }

    /** RSVP oleh peserta itu sendiri. */
    public function respond(string $userId, Event $event, string $rsvp): void
    {
        if (! in_array($rsvp, ['accepted', 'declined', 'pending'], true)) {
            throw new DomainRuleViolation('Tanggapan tidak valid.', 'rsvp');
        }
        $personId = $this->memberships->personIdForUser($userId);
        $participant = $personId === null ? null : EventParticipant::query()->where('event_id', $event->id)->where('person_id', $personId)->first();
        if ($participant === null) {
            throw new DomainRuleViolation('Anda bukan peserta acara ini.', 'rsvp');
        }

        $participant->update(['rsvp' => $rsvp, 'responded_at' => $rsvp === 'pending' ? null : now()]);
        $this->auditor->record('planning.rsvp', $event->household_id, 'event', $event->id, ['rsvp' => $rsvp], $userId);

        if ($event->created_by_user_id !== null && $event->created_by_user_id !== $userId && $rsvp !== 'pending') {
            $name = $this->users->find($userId)->name ?? 'Seorang peserta';
            $this->notifier->notify($event->created_by_user_id, 'planning.rsvp', 'Tanggapan undangan', sprintf('%s %s undangan "%s".', $name, $rsvp === 'accepted' ? 'menerima' : 'menolak', $event->title), ['event_id' => $event->id, 'rsvp' => $rsvp], $event->household_id, '/calendar/events/'.$event->id);
        }
    }

    /** Centang/lepas tugas. Untuk tugas berulang, hanya kemunculan pada $occurrenceDate yang dicentang. */
    public function complete(string $userId, Event $event, bool $done = true, ?string $occurrenceDate = null): void
    {
        if (! $event->isTask()) {
            throw new DomainRuleViolation('Hanya tugas yang dapat dicentang.', 'task');
        }
        if (! $this->access->canCompleteTask($userId, $event)) {
            throw new AuthorizationException('Anda tidak dapat mengubah tugas ini.');
        }

        if ($event->recurrence_rule !== null && $occurrenceDate !== null) {
            $this->mutateException($event, $occurrenceDate, $done);
        } else {
            $event->update(['status' => $done ? 'completed' : 'scheduled', 'completed_at' => $done ? now() : null]);
        }

        $this->auditor->record($done ? 'planning.task_completed' : 'planning.task_reopened', $event->household_id, 'event', $event->id, [], $userId);
    }

    private function mutateException(Event $event, string $date, bool $add): void
    {
        if ($event->recurrence_rule === null) {
            throw new DomainRuleViolation('Acara ini tidak berulang.', 'date');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            throw new DomainRuleViolation('Tanggal pengecualian tidak valid.', 'date');
        }

        $dates = array_values(array_filter((array) $event->exception_dates, 'is_string'));
        $dates = $add ? array_values(array_unique([...$dates, $date])) : array_values(array_diff($dates, [$date]));
        sort($dates);
        $event->update(['exception_dates' => $dates]);
    }

    private function assertCanManage(string $userId, Event $event): void
    {
        if (! $this->access->canManageEvent($userId, $event)) {
            throw new AuthorizationException('Anda tidak dapat mengubah acara ini.');
        }
    }

    private function resolveCalendar(string $userId, string $householdId, mixed $calendarId): Calendar
    {
        if ($calendarId === null || $calendarId === '') {
            $calendar = $this->calendars->household($householdId);
        } else {
            // Selalu dibatasi rumah tangga (anti-IDOR): kalender rumah tangga lain tidak ditemukan.
            $calendar = Calendar::query()->where('household_id', $householdId)->whereKey((string) $calendarId)->first()
                ?? throw new DomainRuleViolation('Kalender tidak ditemukan.', 'calendar_id');
        }

        if (! $this->access->canUseCalendar($userId, $calendar)) {
            throw new AuthorizationException('Anda tidak dapat menambah acara ke kalender ini.');
        }

        return $calendar;
    }

    /**
     * @param  array<int, mixed>  $personIds
     * @return list<string>
     */
    private function validPersons(string $householdId, array $personIds): array
    {
        $out = [];
        foreach (array_unique(array_map('strval', $personIds)) as $personId) {
            if (! $this->memberships->isActiveMemberPerson($personId, $householdId)) {
                throw new DomainRuleViolation('Peserta harus anggota aktif rumah tangga ini.', 'participants');
            }
            $out[] = $personId;
        }

        return $out;
    }

    private function validResponsible(string $householdId, mixed $personId): ?string
    {
        if ($personId === null || $personId === '') {
            return null;
        }
        if (! $this->memberships->isActiveMemberPerson((string) $personId, $householdId)) {
            throw new DomainRuleViolation('Penanggung jawab harus anggota aktif rumah tangga ini.', 'responsible_person_id');
        }

        return (string) $personId;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function attributes(array $input, string $householdId): array
    {
        $kind = (string) ($input['kind'] ?? 'event');
        if (! in_array($kind, ['event', 'task', 'agenda'], true)) {
            throw new DomainRuleViolation('Jenis tidak valid.', 'kind');
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw new DomainRuleViolation('Judul wajib diisi.', 'title');
        }
        $priority = (string) ($input['priority'] ?? 'normal');
        if (! in_array($priority, ['low', 'normal', 'high'], true)) {
            throw new DomainRuleViolation('Prioritas tidak valid.', 'priority');
        }

        $tz = (string) ($input['timezone'] ?? '');
        if ($tz === '') {
            $tz = 'Asia/Jakarta';
        }
        if (! in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            throw new DomainRuleViolation('Zona waktu tidak valid.', 'timezone');
        }

        $allDay = (bool) ($input['all_day'] ?? false);
        [$starts, $ends] = $this->times((string) ($input['starts_at'] ?? ''), isset($input['ends_at']) && $input['ends_at'] !== '' ? (string) $input['ends_at'] : null, $tz, $allDay, $kind);

        return [
            'kind' => $kind,
            'title' => mb_substr($title, 0, 255),
            'description' => isset($input['description']) && $input['description'] !== '' ? (string) $input['description'] : null,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'all_day' => $allDay,
            'timezone' => $tz,
            'location' => isset($input['location']) && $input['location'] !== '' ? mb_substr((string) $input['location'], 0, 255) : null,
            'category' => isset($input['category']) && $input['category'] !== '' ? mb_substr((string) $input['category'], 0, 60) : null,
            'priority' => $priority,
            'visible_to_children' => (bool) ($input['visible_to_children'] ?? false),
        ];
    }

    /** @return array{CarbonImmutable, CarbonImmutable|null} instan UTC */
    private function times(string $start, ?string $end, string $tz, bool $allDay, string $kind): array
    {
        try {
            $s = CarbonImmutable::parse($start, $tz);
            $e = $end === null ? null : CarbonImmutable::parse($end, $tz);
        } catch (\Throwable) {
            throw new DomainRuleViolation('Tanggal/waktu tidak valid.', 'starts_at');
        }

        if ($allDay) {
            $s = $s->startOfDay();
            $e = ($e ?? $s)->startOfDay()->addDay();
        } else {
            $e ??= $kind === 'task' ? null : $s->addHour();
        }

        if ($e !== null && $e->lessThan($s)) {
            throw new DomainRuleViolation('Waktu selesai tidak boleh sebelum waktu mulai.', 'ends_at');
        }

        return [$s->utc(), $e?->utc()];
    }

    /** @param  list<string>  $personIds */
    private function notifyInvited(Event $event, array $personIds, string $actorUserId): void
    {
        $this->notifyParticipants($event, $personIds, $actorUserId, 'planning.event_invited', 'Undangan acara');
    }

    /** @param  list<string>  $personIds */
    private function notifyParticipants(Event $event, array $personIds, string $actorUserId, string $type, string $titlePrefix, bool $withUrl = true): void
    {
        if ($personIds === []) {
            return;
        }
        $actor = $this->users->find($actorUserId)->name ?? 'Anggota keluarga';

        foreach ($personIds as $personId) {
            $target = $this->people->userIdForPerson($personId);
            if ($target === null || $target === $actorUserId) {
                continue;
            }
            $tz = $this->users->find($target)->timezone ?? 'Asia/Jakarta';
            $this->notifier->notify(
                $target,
                $type,
                $titlePrefix.': '.$event->title,
                sprintf('%s · %s', $actor, TimeFormat::when($event->starts_at, $tz, $event->all_day, $event->timezone)),
                ['event_id' => $event->id],
                $event->household_id,
                $withUrl ? '/calendar/events/'.$event->id : '/calendar',
            );
        }
    }
}
