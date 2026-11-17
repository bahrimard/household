<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Contracts;

use App\Modules\Reporting\Data\ExternalEvent;
use Carbon\CarbonInterface;

/**
 * Port integrasi Google Calendar (API resmi, OAuth per pengguna). Adapter nyata dan adapter palsu
 * (default saat kredensial kosong) disediakan modul Reporting. Pemanggil harus siap menangani RuntimeException.
 */
interface GoogleCalendarGateway
{
    public function isConnected(string $userId): bool;

    /** @return list<ExternalEvent> */
    public function listEvents(string $userId, CarbonInterface $from, CarbonInterface $to): array;

    /** @return string id eksternal */
    public function upsertEvent(string $userId, ExternalEvent $event): string;

    public function deleteEvent(string $userId, string $externalId): void;
}
