<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Fake;

use App\Modules\Reporting\Contracts\GoogleCalendarGateway;
use App\Modules\Reporting\Data\ExternalEvent;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Adapter PALSU Google Calendar (disimpan di memori proses). Dipakai bila kredensial Google kosong atau
 * pengguna belum terhubung, serta di tes. TIDAK menyentuh Google; id berawalan "fake-".
 */
final class FakeGoogleCalendarGateway implements GoogleCalendarGateway
{
    /** @var array<string, array<string, ExternalEvent>> userId → externalId → acara */
    private array $events = [];

    public function isConnected(string $userId): bool
    {
        return true;
    }

    public function listEvents(string $userId, CarbonInterface $from, CarbonInterface $to): array
    {
        $fromAt = CarbonImmutable::instance($from);
        $toAt = CarbonImmutable::instance($to);

        return array_values(array_filter(
            $this->events[$userId] ?? [],
            fn (ExternalEvent $e) => $e->startsAt->lte($toAt) && $e->endsAt->gte($fromAt),
        ));
    }

    public function upsertEvent(string $userId, ExternalEvent $event): string
    {
        $id = $event->externalId !== null && $event->externalId !== '' ? $event->externalId : 'fake-evt-'.Str::lower((string) Str::ulid());
        $this->events[$userId][$id] = new ExternalEvent($id, $event->title, $event->startsAt, $event->endsAt, $event->allDay, $event->description, $event->location);

        return $id;
    }

    public function deleteEvent(string $userId, string $externalId): void
    {
        unset($this->events[$userId][$externalId]);
    }
}
