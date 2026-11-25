<?php

declare(strict_types=1);

namespace App\Modules\Planning\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Planning\Application\CalendarAccess;
use App\Modules\Planning\Application\CalendarBoard;
use App\Modules\Planning\Application\CalendarProvisioner;
use App\Modules\Planning\Application\EventService;
use App\Modules\Planning\Application\GoogleCalendarSync;
use App\Modules\Planning\Application\ReminderService;
use App\Modules\Planning\Domain\RecurrenceExpander;
use App\Modules\Planning\Domain\RecurrenceRule;
use App\Modules\Planning\Models\Calendar;
use App\Modules\Planning\Models\Event;
use App\Modules\Planning\Models\PlanningUserSetting;
use App\Modules\Planning\Models\Reminder;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Kalender, acara, tugas, agenda, pengingat (PRD §11). Controller tipis: logika ada di Application. */
final class CalendarController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly CalendarAccess $access,
        private readonly CalendarBoard $board,
        private readonly EventService $events,
        private readonly UserDirectory $users,
        private readonly PersonDirectory $people,
    ) {}

    public function index(Request $request, CalendarProvisioner $provisioner, GoogleCalendarSync $google): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $tz = $this->viewerTimezone($userId);

        $view = in_array($request->query('view'), ['month', 'week', 'list'], true) ? (string) $request->query('view') : 'month';
        $date = $this->parseDate((string) $request->query('date', ''), $tz);

        [$gridStart, $gridEnd, $prev, $next] = match ($view) {
            'week' => [$date->startOfWeek(CarbonInterface::MONDAY), $date->startOfWeek(CarbonInterface::MONDAY)->addDays(7), $date->subDays(7), $date->addDays(7)],
            'list' => [$date->startOfDay(), $date->startOfDay()->addDays(30), $date->subDays(30), $date->addDays(30)],
            default => [
                $date->startOfMonth()->startOfWeek(CarbonInterface::MONDAY),
                $date->endOfMonth()->endOfWeek(CarbonInterface::SUNDAY)->addSecond()->startOfDay(),
                $date->startOfMonth()->subMonth(), $date->startOfMonth()->addMonth(),
            ],
        };

        if ($this->access->canManageCalendars($userId, $householdId)) {
            $provisioner->household($householdId);
            $provisioner->personal($userId, $householdId);
        }

        $items = $this->board->occurrences($userId, $householdId, $gridStart->utc(), $gridEnd->utc());
        $byDay = $this->board->groupByDay($items, $tz);

        return view('planning::calendar.index', [
            'view' => $view,
            'date' => $date,
            'tz' => $tz,
            'gridStart' => $gridStart,
            'gridEnd' => $gridEnd,
            'prev' => $prev->format('Y-m-d'),
            'next' => $next->format('Y-m-d'),
            'byDay' => $byDay,
            'calendars' => $this->access->visibleCalendars($userId, $householdId)->orderByDesc('is_default')->orderBy('name')->get(),
            'canManage' => $this->access->canManageCalendars($userId, $householdId),
            'canAdmin' => in_array($this->access->role($userId, $householdId), ['owner', 'admin'], true),
            'google' => [
                'available' => $google->available(),
                'connected' => $google->connected($userId),
                'auto' => PlanningUserSetting::query()->whereKey($userId)->where('google_household_id', $householdId)->exists(),
            ],
        ]);
    }

    public function create(Request $request): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $tz = $this->viewerTimezone($userId);
        $start = $this->parseDate((string) $request->query('date', ''), $tz)->setTime((int) now($tz)->format('G') + 1, 0);

        return view('planning::events.form', $this->formData($householdId, $userId, null) + [
            'event' => null,
            'defaults' => [
                'kind' => in_array($request->query('kind'), ['event', 'task', 'agenda'], true) ? $request->query('kind') : 'event',
                'starts_at' => $start->format('Y-m-d\TH:i'),
                'ends_at' => $start->addHour()->format('Y-m-d\TH:i'),
                'timezone' => $tz,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $event = $this->events->create((string) $request->user()->id, $householdId, $this->validated($request), $this->recurrence($request));

        return redirect()->route('calendar.events.show', $event->id)->with('status', $event->kind === 'task' ? 'Tugas dibuat.' : 'Acara dibuat.');
    }

    public function show(Request $request, string $event): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findOrFail($userId, $householdId, $event);
        $tz = $this->viewerTimezone($userId);

        $participants = $model->participants()->get();
        $names = $this->people->findMany($participants->pluck('person_id')->map(fn ($v) => (string) $v)->all());
        $myPersonId = $this->people->personIdForUser($userId);

        $next = [];
        if ($model->recurrence_rule !== null) {
            $now = CarbonImmutable::now('UTC');
            $next = app(RecurrenceExpander::class)->expand($model->rule(), $model->starts_at, $model->ends_at ?? $model->starts_at, $model->timezone, $now, $now->addYear(), (array) $model->exception_dates, $model->all_day, 8);
        }

        return view('planning::events.show', [
            'event' => $model,
            'calendar' => $model->calendar,
            'tz' => $tz,
            'participants' => $participants,
            'names' => $names,
            'myPersonId' => $myPersonId,
            'myRsvp' => $participants->firstWhere('person_id', $myPersonId)?->rsvp,
            'reminders' => Reminder::query()->where('event_id', $model->id)->where('user_id', $userId)->orderBy('offset_minutes')->get(),
            'next' => $next,
            'recurrenceText' => $model->recurrence_rule === null ? null : $model->rule()->describe(),
            'canManage' => $this->access->canManageEvent($userId, $model),
            'canComplete' => $model->isTask() && $this->access->canCompleteTask($userId, $model),
            'responsible' => $model->responsible_person_id === null ? null : ($this->people->findPerson($model->responsible_person_id)?->fullName),
            'google' => app(GoogleCalendarSync::class)->connected($userId),
        ]);
    }

    public function edit(Request $request, string $event): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findOrFail($userId, $householdId, $event);
        abort_unless($this->access->canManageEvent($userId, $model), 403);

        return view('planning::events.form', $this->formData($householdId, $userId, $model) + ['event' => $model, 'defaults' => []]);
    }

    public function update(Request $request, string $event): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findOrFail($userId, $householdId, $event);
        abort_unless($this->access->canManageEvent($userId, $model), 403);

        $this->events->update($userId, $model, $this->validated($request), $this->recurrence($request));

        return redirect()->route('calendar.events.show', $model->id)->with('status', 'Perubahan disimpan.');
    }

    public function destroy(Request $request, string $event): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findOrFail($userId, $householdId, $event);
        abort_unless($this->access->canManageEvent($userId, $model), 403);

        $this->events->delete($userId, $model);

        return redirect()->route('calendar.index')->with('status', 'Dihapus.');
    }

    public function rsvp(Request $request, string $event): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findOrFail($userId, $householdId, $event);
        $data = $request->validate(['rsvp' => ['required', Rule::in(['accepted', 'declined', 'pending'])]]);

        $this->events->respond($userId, $model, $data['rsvp']);

        return back()->with('status', 'Tanggapan Anda disimpan.');
    }

    public function complete(Request $request, string $event): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findOrFail($userId, $householdId, $event);
        $data = $request->validate(['done' => ['sometimes', 'boolean'], 'occurrence' => ['nullable', 'date_format:Y-m-d']]);

        $this->events->complete($userId, $model, (bool) ($data['done'] ?? true), $data['occurrence'] ?? null);

        return back()->with('status', ($data['done'] ?? true) ? 'Tugas ditandai selesai.' : 'Tugas dibuka kembali.');
    }

    public function exception(Request $request, string $event): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findOrFail($userId, $householdId, $event);
        abort_unless($this->access->canManageEvent($userId, $model), 403);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'restore' => ['sometimes', 'boolean']]);

        $request->boolean('restore') ? $this->events->removeException($userId, $model, $data['date']) : $this->events->addException($userId, $model, $data['date']);

        return back()->with('status', 'Kemunculan acara diperbarui.');
    }

    public function storeReminder(Request $request, string $event, ReminderService $reminders): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findOrFail($userId, $householdId, $event);
        $data = $request->validate([
            'offset_minutes' => ['required', 'integer', 'min:0', 'max:'.ReminderService::MAX_OFFSET_MINUTES],
            'channel' => ['required', Rule::in(['in_app', 'email'])],
        ]);

        $reminders->addToEvent($userId, $model, (int) $data['offset_minutes'], $data['channel']);

        return back()->with('status', 'Pengingat ditambahkan.');
    }

    public function storeStandaloneReminder(Request $request, ReminderService $reminders): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'remind_at' => ['required', 'date'],
            'channel' => ['required', Rule::in(['in_app', 'email'])],
        ]);

        $reminders->addStandalone($userId, $householdId, $data['title'], CarbonImmutable::parse($data['remind_at'], $this->viewerTimezone($userId))->utc(), $data['channel']);

        return back()->with('status', 'Pengingat ditambahkan.');
    }

    public function destroyReminder(Request $request, string $reminder, ReminderService $reminders): RedirectResponse
    {
        $this->current->requireId();
        abort_unless($reminders->remove((string) $request->user()->id, $reminder), 404);

        return back()->with('status', 'Pengingat dihapus.');
    }

    public function storeCalendar(Request $request, Auditor $auditor): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'scope' => ['required', Rule::in(['personal', 'household'])],
            'visibility' => ['nullable', Rule::in(['private', 'household'])],
        ]);

        $personal = $data['scope'] === 'personal';
        abort_if(! $personal && ! in_array($this->access->role($userId, $householdId), ['owner', 'admin'], true), 403);

        $calendar = Calendar::query()->create([
            'household_id' => $householdId,
            'owner_user_id' => $personal ? $userId : null,
            'name' => $data['name'],
            'color' => $data['color'],
            'visibility' => $personal ? ($data['visibility'] ?? 'private') : 'household',
            'is_default' => false,
        ]);
        $auditor->record('planning.calendar_created', $householdId, 'calendar', $calendar->id, ['personal' => $personal], $userId);

        return back()->with('status', 'Kalender dibuat.');
    }

    public function destroyCalendar(Request $request, string $calendar, Auditor $auditor): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = Calendar::query()->where('household_id', $householdId)->whereKey($calendar)->firstOrFail();

        $allowed = $model->owner_user_id === $userId || ($model->owner_user_id === null && in_array($this->access->role($userId, $householdId), ['owner', 'admin'], true));
        abort_unless($allowed, 403);
        if ($model->is_default) {
            return back()->withErrors(['calendar' => 'Kalender bawaan tidak dapat dihapus.']);
        }

        $auditor->record('planning.calendar_deleted', $householdId, 'calendar', $model->id, [], $userId);
        $model->delete();

        return back()->with('status', 'Kalender dihapus.');
    }

    public function googlePull(Request $request, GoogleCalendarSync $google): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $result = $google->pull((string) $request->user()->id, $householdId, CarbonImmutable::now('UTC')->subDays(7), CarbonImmutable::now('UTC')->addDays(90));

        return back()->with('status', "Sinkron selesai: {$result['imported']} baru, {$result['updated']} diperbarui.");
    }

    public function googlePush(Request $request, string $event, GoogleCalendarSync $google): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findOrFail($userId, $householdId, $event);

        $count = $google->push($userId, $householdId, [$model->id]);

        return back()->with('status', $count > 0 ? 'Acara dikirim ke Google Calendar.' : 'Acara ini tidak dapat dikirim.');
    }

    public function googleSettings(Request $request): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('calendar.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;

        PlanningUserSetting::query()->updateOrCreate(['user_id' => $userId], ['google_household_id' => $request->boolean('auto') ? $householdId : null]);

        return back()->with('status', 'Pengaturan sinkron disimpan.');
    }

    // ---- pembantu ----

    private function findOrFail(string $userId, string $householdId, string $eventId): Event
    {
        return $this->access->find($userId, $householdId, $eventId) ?? abort(404);
    }

    private function viewerTimezone(string $userId): string
    {
        return $this->users->find($userId)->timezone ?? 'Asia/Jakarta';
    }

    private function parseDate(string $value, string $tz): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return CarbonImmutable::parse($value, $tz)->startOfDay();
        }

        return CarbonImmutable::now($tz)->startOfDay();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'calendar_id' => ['nullable', 'uuid'],
            'kind' => ['required', Rule::in(['event', 'task', 'agenda'])],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'all_day' => ['sometimes', 'boolean'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date'],
            'timezone' => ['nullable', Rule::in(DateTimeZone::listIdentifiers())],
            'location' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:60'],
            'priority' => ['nullable', Rule::in(['low', 'normal', 'high'])],
            'participants' => ['sometimes', 'array', 'max:50'],
            'participants.*' => ['uuid'],
            'responsible_person_id' => ['nullable', 'uuid'],
            'visible_to_children' => ['sometimes', 'boolean'],
        ]);
        $data['all_day'] = $request->boolean('all_day');
        $data['visible_to_children'] = $request->boolean('visible_to_children');

        return $data;
    }

    private function recurrence(Request $request): ?RecurrenceRule
    {
        $data = $request->validate([
            'recurrence_freq' => ['nullable', Rule::in(RecurrenceRule::FREQS)],
            'recurrence_interval' => ['nullable', 'integer', 'min:1', 'max:999'],
            'recurrence_end' => ['nullable', Rule::in(['never', 'count', 'until'])],
            'recurrence_count' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'recurrence_until' => ['nullable', 'date_format:Y-m-d'],
            'recurrence_byday' => ['sometimes', 'array'],
            'recurrence_byday.*' => ['string', 'regex:/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/'],
        ]);
        if (empty($data['recurrence_freq'])) {
            return null;
        }
        $end = $data['recurrence_end'] ?? 'never';

        return RecurrenceRule::make(
            $data['recurrence_freq'],
            (int) ($data['recurrence_interval'] ?? 1),
            $end === 'count' ? (int) ($data['recurrence_count'] ?? 1) : null,
            $end === 'until' ? ($data['recurrence_until'] ?? null) : null,
            array_values($data['recurrence_byday'] ?? []),
        );
    }

    /** @return array<string, mixed> */
    private function formData(string $householdId, string $userId, ?Event $event): array
    {
        $members = $this->people->membersOf($householdId);
        $rule = $event?->rule();

        return [
            'calendars' => $this->access->visibleCalendars($userId, $householdId)->orderByDesc('is_default')->orderBy('name')->get()
                ->filter(fn (Calendar $c) => $this->access->canUseCalendar($userId, $c))->values(),
            'members' => collect($members)->mapWithKeys(fn ($p) => [$p->id => $p->fullName])->all(),
            'selected' => $event?->participants()->pluck('person_id')->map(fn ($v) => (string) $v)->all() ?? [],
            'rule' => $rule,
            'timezones' => DateTimeZone::listIdentifiers(),
        ];
    }
}
