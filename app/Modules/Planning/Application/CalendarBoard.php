<?php

declare(strict_types=1);

namespace App\Modules\Planning\Application;

use App\Modules\Planning\Domain\RecurrenceExpander;
use App\Modules\Planning\Models\Event;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** Menyusun kemunculan acara (termasuk yang berulang) dalam rentang untuk tampilan bulan/minggu/agenda. */
final class CalendarBoard
{
    public function __construct(
        private readonly CalendarAccess $access,
        private readonly RecurrenceExpander $expander,
    ) {}

    /**
     * @return list<array{event: Event, startsAt: CarbonImmutable, endsAt: CarbonImmutable, originalDate: string, done: bool}>
     */
    public function occurrences(string $userId, string $householdId, CarbonImmutable $from, CarbonImmutable $to, int $limit = 1500): array
    {
        if (! $this->access->canView($userId, $householdId)) {
            return [];
        }

        $events = $this->access->visibleEvents($userId, $householdId)
            ->where(function (Builder $q) use ($from, $to) {
                $q->where(fn (Builder $w) => $w->whereNull('events.recurrence_rule')->where('events.starts_at', '<', $to)
                    ->whereRaw('COALESCE(events.ends_at, events.starts_at) >= ?', [$from]))
                    ->orWhere(fn (Builder $w) => $w->whereNotNull('events.recurrence_rule')->where('events.starts_at', '<', $to));
            })
            ->with(['calendar', 'participants'])->orderBy('events.starts_at')->limit(1000)->get();

        $items = [];
        foreach ($events as $event) {
            $exceptions = array_values(array_filter((array) $event->exception_dates, 'is_string'));
            $isTask = $event->isTask();
            $occurrences = $this->expander->expand(
                $event->rule(), $event->starts_at, $event->ends_at ?? $event->starts_at, $event->timezone,
                $from, $to, $isTask ? [] : $exceptions, $event->all_day, 400,
            );
            foreach ($occurrences as $o) {
                $done = $isTask && ($event->recurrence_rule !== null ? in_array($o->originalDate, $exceptions, true) : $event->status === 'completed');
                $items[] = ['event' => $event, 'startsAt' => $o->startsAt, 'endsAt' => $o->endsAt, 'originalDate' => $o->originalDate, 'done' => $done];
            }
        }

        usort($items, fn (array $a, array $b) => $a['startsAt'] <=> $b['startsAt']);

        return array_slice($items, 0, $limit);
    }

    /**
     * Kelompokkan per tanggal lokal penampil. Acara berhari banyak muncul di setiap harinya.
     *
     * @param  list<array{event: Event, startsAt: CarbonImmutable, endsAt: CarbonImmutable, originalDate: string, done: bool}>  $items
     * @return array<string, list<array{event: Event, startsAt: CarbonImmutable, endsAt: CarbonImmutable, originalDate: string, done: bool}>>
     */
    public function groupByDay(array $items, string $viewerTimezone): array
    {
        $days = [];
        foreach ($items as $item) {
            $tz = $item['event']->all_day ? $item['event']->timezone : $viewerTimezone;
            $start = $item['startsAt']->setTimezone($tz)->startOfDay();
            $endMoment = $item['endsAt']->setTimezone($tz);
            // Akhir eksklusif bila tepat tengah malam (acara sehari penuh / selesai 00:00).
            $last = ($endMoment->equalTo($endMoment->startOfDay()) && $endMoment->greaterThan($item['startsAt']->setTimezone($tz))) ? $endMoment->subDay()->startOfDay() : $endMoment->startOfDay();
            if ($last->lessThan($start)) {
                $last = $start;
            }
            for ($d = $start, $n = 0; $d->lessThanOrEqualTo($last) && $n < 62; $d = $d->addDay(), $n++) {
                $days[$d->format('Y-m-d')][] = $item;
            }
        }
        ksort($days);

        return $days;
    }
}
