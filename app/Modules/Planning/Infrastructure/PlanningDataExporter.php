<?php

declare(strict_types=1);

namespace App\Modules\Planning\Infrastructure;

use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use Illuminate\Support\Facades\DB;

/** Ekspor data pribadi Planning (PRD §16.3): acara yang dibuat/diikuti, pengingat, notifikasi, preferensi. */
final class PlanningDataExporter implements PersonalDataExporter
{
    public function __construct(private readonly MembershipLookup $memberships) {}

    public function key(): string
    {
        return 'planning';
    }

    public function export(string $userId): array
    {
        $personId = $this->memberships->personIdForUser($userId);
        $cols = ['id', 'household_id', 'kind', 'title', 'description', 'starts_at', 'ends_at', 'all_day', 'timezone', 'location', 'status', 'recurrence_rule'];

        $created = DB::table('events')->where('created_by_user_id', $userId)->get($cols);
        $participating = $personId === null ? collect() : DB::table('events as e')->join('event_participants as ep', 'ep.event_id', '=', 'e.id')
            ->where('ep.person_id', $personId)->get(['e.id', 'e.title', 'e.starts_at', 'e.ends_at', 'ep.rsvp']);

        return [
            'calendars' => DB::table('calendars')->where('owner_user_id', $userId)->get(['id', 'household_id', 'name', 'visibility']),
            'events_created' => $created,
            'events_participating' => $participating,
            'reminders' => DB::table('reminders')->where('user_id', $userId)->get(['id', 'event_id', 'title', 'offset_minutes', 'remind_at', 'channel', 'status', 'sent_at']),
            'notifications' => DB::table('notifications')->where('user_id', $userId)->get(['id', 'type', 'title', 'body', 'url', 'read_at', 'created_at']),
            'settings' => DB::table('planning_user_settings')->where('user_id', $userId)->first(['email_enabled', 'google_household_id', 'google_last_synced_at']),
        ];
    }
}
