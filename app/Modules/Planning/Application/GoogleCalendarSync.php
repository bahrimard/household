<?php

declare(strict_types=1);

namespace App\Modules\Planning\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Planning\Models\Calendar;
use App\Modules\Planning\Models\Event;
use App\Modules\Reporting\Contracts\GoogleCalendarGateway;
use App\Modules\Reporting\Data\ExternalEvent;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sinkron manual Google Calendar (PRD §11.4) lewat port GoogleCalendarGateway (modul Reporting).
 * Tarik: acara eksternal diimpor ke kalender pribadi pengguna (idempoten lewat external_id).
 * Dorong: acara terpilih dikirim ke Google; id eksternalnya disimpan.
 * Bila gateway belum terikat/terhubung, pemanggil mendapat DomainRuleViolation yang ramah (tanpa error 500).
 */
final class GoogleCalendarSync
{
    public function __construct(
        private readonly CalendarAccess $access,
        private readonly CalendarProvisioner $calendars,
        private readonly UserDirectory $users,
        private readonly Auditor $auditor,
    ) {}

    public function available(): bool
    {
        return app()->bound(GoogleCalendarGateway::class);
    }

    public function connected(string $userId): bool
    {
        if (! $this->available()) {
            return false;
        }
        try {
            return app(GoogleCalendarGateway::class)->isConnected($userId);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{imported: int, updated: int} */
    public function pull(string $userId, string $householdId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $gateway = $this->gateway($userId);
        if (! $this->access->canManageCalendars($userId, $householdId)) {
            throw new DomainRuleViolation('Anda tidak memiliki izin mengelola kalender.', 'google');
        }

        try {
            $external = $gateway->listEvents($userId, $from, $to);
        } catch (RuntimeException $e) {
            Log::warning('Tarik Google Calendar gagal', ['user_id' => $userId, 'error' => $e::class]);
            throw new DomainRuleViolation('Gagal menghubungi Google Calendar. Coba lagi nanti.', 'google');
        }

        $calendar = $this->calendars->personal($userId, $householdId);
        $tz = $this->users->find($userId)->timezone ?? 'Asia/Jakarta';
        $imported = 0;
        $updated = 0;

        foreach ($external as $item) {
            if ($item->externalId === null || $item->externalId === '') {
                continue;
            }
            $attrs = [
                'title' => mb_substr($item->title, 0, 255),
                'description' => $item->description,
                'starts_at' => $item->startsAt->utc(),
                'ends_at' => $item->endsAt->lessThan($item->startsAt) ? $item->startsAt->utc() : $item->endsAt->utc(),
                'all_day' => $item->allDay,
                'location' => $item->location === null ? null : mb_substr($item->location, 0, 255),
            ];

            $existing = Event::query()->where('calendar_id', $calendar->id)->where('external_id', $item->externalId)->first();
            if ($existing !== null) {
                $existing->fill($attrs)->save();
                $updated++;

                continue;
            }
            Event::query()->create($attrs + [
                'household_id' => $householdId, 'calendar_id' => $calendar->id, 'kind' => 'event', 'timezone' => $tz,
                'external_id' => $item->externalId, 'created_by_user_id' => $userId,
            ]);
            $imported++;
        }

        $this->auditor->record('planning.google_pulled', $householdId, 'calendar', $calendar->id, ['imported' => $imported, 'updated' => $updated], $userId);

        return ['imported' => $imported, 'updated' => $updated];
    }

    /**
     * Dorong acara terpilih (hanya yang boleh dikelola pengguna; tugas dan acara berulang dikirim sebagai satu acara).
     *
     * @param  list<string>  $eventIds
     */
    public function push(string $userId, string $householdId, array $eventIds): int
    {
        $gateway = $this->gateway($userId);
        $pushed = 0;

        foreach ($eventIds as $id) {
            $event = $this->access->find($userId, $householdId, $id);
            if ($event === null || ! $this->access->canManageEvent($userId, $event) || $event->isTask()) {
                continue;
            }

            try {
                $externalId = $gateway->upsertEvent($userId, new ExternalEvent(
                    $event->external_id, $event->title, $event->starts_at, $event->ends_at ?? $event->starts_at->addHour(),
                    $event->all_day, $event->description, $event->location,
                ));
            } catch (RuntimeException $e) {
                Log::warning('Dorong Google Calendar gagal', ['user_id' => $userId, 'error' => $e::class]);
                throw new DomainRuleViolation('Gagal mengirim ke Google Calendar. Coba lagi nanti.', 'google');
            }

            if ($event->external_id !== $externalId) {
                $event->update(['external_id' => $externalId]);
            }
            $this->auditor->record('planning.google_pushed', $householdId, 'event', $event->id, [], $userId);
            $pushed++;
        }

        return $pushed;
    }

    private function gateway(string $userId): GoogleCalendarGateway
    {
        if (! $this->available()) {
            throw new DomainRuleViolation('Integrasi Google Calendar belum aktif.', 'google');
        }
        $gateway = app(GoogleCalendarGateway::class);
        if (! $gateway->isConnected($userId)) {
            throw new DomainRuleViolation('Akun Google Anda belum terhubung.', 'google');
        }

        return $gateway;
    }
}
