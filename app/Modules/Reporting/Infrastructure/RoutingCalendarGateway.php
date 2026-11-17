<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Reporting\Contracts\GoogleCalendarGateway;
use App\Modules\Reporting\Data\ExternalEvent;
use App\Modules\Reporting\Infrastructure\Fake\FakeGoogleCalendarGateway;
use App\Modules\Reporting\Infrastructure\Google\GatewaySelector;
use App\Modules\Reporting\Infrastructure\Google\GoogleCredentials;
use App\Modules\Reporting\Infrastructure\Google\HttpGoogleCalendarGateway;
use Carbon\CarbonInterface;

/**
 * Adapter yang diikat ke kontrak: mendelegasikan ke adapter nyata (Google) bila kredensial ada dan pengguna
 * terhubung, selain itu ke adapter palsu. `isConnected()` hanya true untuk koneksi NYATA.
 */
final class RoutingCalendarGateway implements GoogleCalendarGateway
{
    public function __construct(
        private readonly GatewaySelector $selector,
        private readonly HttpGoogleCalendarGateway $real,
        private readonly FakeGoogleCalendarGateway $fake,
    ) {}

    public function isConnected(string $userId): bool
    {
        return $this->selector->useReal($userId, GoogleCredentials::SCOPE_CALENDAR) && $this->real->isConnected($userId);
    }

    public function listEvents(string $userId, CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->pick($userId)->listEvents($userId, $from, $to);
    }

    public function upsertEvent(string $userId, ExternalEvent $event): string
    {
        return $this->pick($userId)->upsertEvent($userId, $event);
    }

    public function deleteEvent(string $userId, string $externalId): void
    {
        $this->pick($userId)->deleteEvent($userId, $externalId);
    }

    private function pick(string $userId): GoogleCalendarGateway
    {
        return $this->selector->useReal($userId, GoogleCredentials::SCOPE_CALENDAR) ? $this->real : $this->fake;
    }
}
