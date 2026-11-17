<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

use App\Modules\Reporting\Contracts\GoogleCalendarGateway;
use App\Modules\Reporting\Data\ExternalEvent;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Adapter nyata Google Calendar API v3 (kalender "primary" milik pengguna). Dipakai hanya bila kredensial ada
 * dan pengguna terhubung (dipilih oleh RoutingCalendarGateway). Belum diverifikasi terhadap Google sungguhan.
 *
 * Konvensi acara seharian: `endsAt` = hari TERAKHIR (inklusif); Google memakai tanggal akhir eksklusif,
 * sehingga dikirim endsAt+1 hari dan dikurangi 1 hari saat dibaca.
 */
final class HttpGoogleCalendarGateway implements GoogleCalendarGateway
{
    private const BASE = 'https://www.googleapis.com/calendar/v3/calendars/primary/events';

    private const MAX_PAGES = 5;

    public function __construct(private readonly GoogleApiClient $api, private readonly ConnectionStore $store) {}

    public function isConnected(string $userId): bool
    {
        return $this->store->hasScope($userId, GoogleCredentials::SCOPE_CALENDAR);
    }

    public function listEvents(string $userId, CarbonInterface $from, CarbonInterface $to): array
    {
        $events = [];
        $pageToken = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->api->request($userId, 'GET', self::BASE, ['query' => array_filter([
                'timeMin' => $from->toIso8601String(),
                'timeMax' => $to->toIso8601String(),
                'singleEvents' => 'true',
                'orderBy' => 'startTime',
                'maxResults' => 250,
                'pageToken' => $pageToken,
            ], fn ($v) => $v !== null)]);

            foreach ((array) $response->json('items', []) as $item) {
                $event = is_array($item) ? $this->fromGoogle($item) : null;
                if ($event !== null) {
                    $events[] = $event;
                }
            }

            $pageToken = $response->json('nextPageToken');
            if (! is_string($pageToken) || $pageToken === '') {
                break;
            }
        }

        return $events;
    }

    public function upsertEvent(string $userId, ExternalEvent $event): string
    {
        $body = $this->toGoogle($event);

        if ($event->externalId !== null && $event->externalId !== '') {
            $response = $this->api->request($userId, 'PUT', self::BASE.'/'.rawurlencode($event->externalId), ['json' => $body], allow: [404]);
            if ($response->successful()) {
                return (string) ($response->json('id') ?? $event->externalId);
            }
            // 404: acara sudah dihapus di Google → buat ulang.
        }

        $response = $this->api->request($userId, 'POST', self::BASE, ['json' => $body]);
        $id = $response->json('id');
        if (! is_string($id) || $id === '') {
            throw new GoogleApiException('Respons Google Calendar tidak berisi id acara.', $response->status());
        }

        return $id;
    }

    public function deleteEvent(string $userId, string $externalId): void
    {
        // 404/410 = sudah terhapus: penghapusan bersifat idempoten.
        $this->api->request($userId, 'DELETE', self::BASE.'/'.rawurlencode($externalId), [], allow: [404, 410]);
    }

    /** @return array<string, mixed> */
    private function toGoogle(ExternalEvent $event): array
    {
        $body = ['summary' => $event->title];
        if ($event->description !== null) {
            $body['description'] = $event->description;
        }
        if ($event->location !== null) {
            $body['location'] = $event->location;
        }

        if ($event->allDay) {
            $body['start'] = ['date' => $event->startsAt->toDateString()];
            $body['end'] = ['date' => $event->endsAt->addDay()->toDateString()];
        } else {
            $body['start'] = ['dateTime' => $event->startsAt->utc()->toIso8601String(), 'timeZone' => 'UTC'];
            $body['end'] = ['dateTime' => $event->endsAt->utc()->toIso8601String(), 'timeZone' => 'UTC'];
        }

        return $body;
    }

    /** @param  array<string, mixed>  $item */
    private function fromGoogle(array $item): ?ExternalEvent
    {
        if (($item['status'] ?? '') === 'cancelled' || ! isset($item['id'])) {
            return null;
        }

        $start = $item['start'] ?? [];
        $end = $item['end'] ?? [];
        if (isset($start['date'])) {
            $startsAt = CarbonImmutable::parse((string) $start['date'], 'UTC')->startOfDay();
            $endsAt = isset($end['date']) ? CarbonImmutable::parse((string) $end['date'], 'UTC')->subDay()->startOfDay() : $startsAt;
            $allDay = true;
        } elseif (isset($start['dateTime'])) {
            $startsAt = CarbonImmutable::parse((string) $start['dateTime'])->utc();
            $endsAt = isset($end['dateTime']) ? CarbonImmutable::parse((string) $end['dateTime'])->utc() : $startsAt;
            $allDay = false;
        } else {
            return null;
        }

        return new ExternalEvent(
            (string) $item['id'], (string) ($item['summary'] ?? '(tanpa judul)'), $startsAt, $endsAt, $allDay,
            isset($item['description']) ? (string) $item['description'] : null,
            isset($item['location']) ? (string) $item['location'] : null,
        );
    }
}
