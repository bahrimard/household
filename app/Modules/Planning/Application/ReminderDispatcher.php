<?php

declare(strict_types=1);

namespace App\Modules\Planning\Application;

use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Planning\Contracts\Notifier;
use App\Modules\Planning\Domain\RecurrenceExpander;
use App\Modules\Planning\Models\Event;
use App\Modules\Planning\Models\Reminder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Mengirim pengingat yang jatuh tempo. Idempoten: setiap pengingat "diklaim" lewat UPDATE bersyarat atomik
 * sebelum dikirim, sehingga menjalankan perintah dua kali (atau dua proses bersamaan) tidak menggandakan notifikasi.
 *
 * Pengingat yang terlambat lebih dari LOOKBACK_HOURS (mis. sistem mati lama) ditandai `missed`, tidak dikirim.
 * Untuk acara berulang hanya kemunculan terbaru yang jatuh tempo yang diingatkan; `last_occurrence_at` mencegah ulang.
 */
final class ReminderDispatcher
{
    public const LOOKBACK_HOURS = 24;

    public function __construct(
        private readonly Notifier $notifier,
        private readonly UserDirectory $users,
        private readonly PersonDirectory $people,
        private readonly CalendarAccess $access,
        private readonly RecurrenceExpander $expander,
    ) {}

    /** @return int jumlah notifikasi yang dikirim */
    public function dispatchDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now('UTC');

        return $this->dispatchStandalone($now) + $this->dispatchForEvents($now) + $this->notifyOverdueTasks($now);
    }

    private function dispatchStandalone(CarbonImmutable $now): int
    {
        $sent = 0;
        $earliest = $now->subHours(self::LOOKBACK_HOURS);

        Reminder::query()->whereNull('event_id')->where('status', 'pending')->where('remind_at', '<=', $now)
            ->orderBy('remind_at')->limit(1000)->get()->each(function (Reminder $r) use ($now, $earliest, &$sent) {
                if ($r->remind_at !== null && $r->remind_at->lessThan($earliest)) {
                    Reminder::query()->whereKey($r->id)->where('status', 'pending')->update(['status' => 'missed', 'updated_at' => $now]);

                    return;
                }
                $claimed = Reminder::query()->whereKey($r->id)->where('status', 'pending')->update(['status' => 'sent', 'sent_at' => $now, 'updated_at' => $now]);
                if ($claimed === 1 && $this->access->canView($r->user_id, $r->household_id)) {
                    $this->notifier->notify($r->user_id, 'planning.reminder', 'Pengingat: '.(string) $r->title, 'Pengingat yang Anda buat.', ['reminder_id' => $r->id], $r->household_id, '/calendar');
                    $sent++;
                }
            });

        return $sent;
    }

    private function dispatchForEvents(CarbonImmutable $now): int
    {
        $sent = 0;

        Reminder::query()->select('reminders.*')->join('events', 'events.id', '=', 'reminders.event_id')
            ->where('reminders.status', 'pending')->where('events.status', 'scheduled')
            ->where(function (Builder $q) use ($now) {
                $q->whereNotNull('events.recurrence_rule')
                    ->orWhereRaw("events.starts_at - (reminders.offset_minutes * interval '1 minute') <= ?", [$now]);
            })
            ->orderBy('reminders.created_at')->with('event.calendar')
            ->chunkById(200, function ($reminders) use ($now, &$sent) {
                foreach ($reminders as $reminder) {
                    /** @var Reminder $reminder */
                    $sent += $this->process($reminder, $now);
                }
            }, 'reminders.id', 'id');

        return $sent;
    }

    private function process(Reminder $reminder, CarbonImmutable $now): int
    {
        $event = $reminder->event;
        if ($event === null) {
            return 0;
        }

        // Pemilik pengingat harus masih boleh melihat acara (keanggotaan dicabut / acara menjadi pribadi → batal, tanpa bocor judul).
        if ($this->access->find($reminder->user_id, $event->household_id, $event->id) === null) {
            Reminder::query()->whereKey($reminder->id)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => $now]);

            return 0;
        }

        $offset = (int) $reminder->offset_minutes;
        $earliestFire = $now->subHours(self::LOOKBACK_HOURS);

        if ($event->recurrence_rule === null) {
            $fireAt = $event->starts_at->subMinutes($offset);
            if ($fireAt->greaterThan($now)) {
                return 0;
            }
            if ($fireAt->lessThan($earliestFire)) {
                Reminder::query()->whereKey($reminder->id)->where('status', 'pending')->update(['status' => 'missed', 'updated_at' => $now]);

                return 0;
            }
            $claimed = Reminder::query()->whereKey($reminder->id)->where('status', 'pending')
                ->update(['status' => 'sent', 'sent_at' => $now, 'last_occurrence_at' => $event->starts_at, 'updated_at' => $now]);

            return $claimed === 1 ? $this->deliver($reminder, $event, $event->starts_at) : 0;
        }

        // Berulang: kemunculan dengan (mulai - offset) di jendela (now - lookback, now].
        $windowFrom = $earliestFire->addMinutes($offset);
        $occurrences = $this->expander->expand(
            $event->rule(), $event->starts_at, $event->ends_at ?? $event->starts_at, $event->timezone,
            $windowFrom, $now->addMinutes($offset)->addSecond(), (array) $event->exception_dates, $event->all_day, 100,
        );

        $due = null;
        foreach ($occurrences as $o) {
            if ($o->startsAt->lessThanOrEqualTo($windowFrom)) {
                continue;
            }
            if ($reminder->last_occurrence_at !== null && $o->startsAt->lessThanOrEqualTo($reminder->last_occurrence_at)) {
                continue;
            }
            $due = $o; // yang terakhir (terbaru) menang
        }
        if ($due === null) {
            return 0;
        }

        $claimed = Reminder::query()->whereKey($reminder->id)->where('status', 'pending')
            ->where(fn (Builder $q) => $q->whereNull('last_occurrence_at')->orWhere('last_occurrence_at', '<', $due->startsAt))
            ->update(['last_occurrence_at' => $due->startsAt, 'sent_at' => $now, 'updated_at' => $now]);

        return $claimed === 1 ? $this->deliver($reminder, $event, $due->startsAt) : 0;
    }

    private function deliver(Reminder $reminder, Event $event, CarbonImmutable $occurrenceStart): int
    {
        $user = $this->users->find($reminder->user_id);
        if ($user === null || ! $user->isActive()) {
            return 0;
        }

        $offset = (int) $reminder->offset_minutes;
        $lead = $offset === 0 ? 'Dimulai sekarang' : 'Dimulai dalam '.$this->humanOffset($offset);

        $this->notifier->notify(
            $reminder->user_id,
            'planning.reminder',
            'Pengingat: '.$event->title,
            sprintf('%s · %s%s', $lead, TimeFormat::when($occurrenceStart, $user->timezone, $event->all_day, $event->timezone), $event->location !== null ? ' · '.$event->location : ''),
            ['event_id' => $event->id, 'reminder_id' => $reminder->id, 'occurrence' => $occurrenceStart->toIso8601String(), 'channel' => $reminder->channel],
            $event->household_id,
            '/calendar/events/'.$event->id,
        );

        return 1;
    }

    /** Tugas yang lewat jatuh tempo dan belum selesai: ingatkan pembuat/penanggung jawab sekali saja. */
    private function notifyOverdueTasks(CarbonImmutable $now): int
    {
        $sent = 0;

        Event::query()->where('kind', 'task')->where('status', 'scheduled')->whereNull('recurrence_rule')
            ->whereNull('overdue_notified_at')->where('starts_at', '<', $now)->orderBy('starts_at')->limit(500)->get()
            ->each(function (Event $task) use ($now, &$sent) {
                $claimed = Event::query()->whereKey($task->id)->whereNull('overdue_notified_at')->update(['overdue_notified_at' => $now]);
                if ($claimed !== 1) {
                    return;
                }
                $recipients = [];
                if ($task->created_by_user_id !== null) {
                    $recipients[] = $task->created_by_user_id;
                }
                if ($task->responsible_person_id !== null) {
                    $userId = $this->userForPerson($task->responsible_person_id);
                    if ($userId !== null) {
                        $recipients[] = $userId;
                    }
                }
                foreach (array_unique($recipients) as $userId) {
                    if ($this->access->find($userId, $task->household_id, $task->id) === null) {
                        continue;
                    }
                    $this->notifier->notify($userId, 'planning.task_overdue', 'Tugas terlambat: '.$task->title, 'Tugas ini sudah melewati jatuh tempo dan belum selesai.', ['event_id' => $task->id], $task->household_id, '/calendar/events/'.$task->id);
                    $sent++;
                }
            });

        return $sent;
    }

    private function userForPerson(string $personId): ?string
    {
        return $this->people->userIdForPerson($personId);
    }

    private function humanOffset(int $minutes): string
    {
        return match (true) {
            $minutes % 10080 === 0 => ($minutes / 10080).' minggu',
            $minutes % 1440 === 0 => ($minutes / 1440).' hari',
            $minutes % 60 === 0 => ($minutes / 60).' jam',
            default => $minutes.' menit',
        };
    }
}
