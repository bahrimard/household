<?php

declare(strict_types=1);

namespace App\Modules\Planning\Contracts;

use App\Modules\Planning\Data\EventSummary;

/** Kontrak baca acara untuk modul lain (mis. Media menautkan aktivitas ke acara kalender). Hanya acara yang terlihat oleh pengguna. */
interface EventDirectory
{
    /** @return list<EventSummary> acara yang dapat dilihat pengguna di rumah tangga itu, terbaru dahulu */
    public function linkable(string $userId, string $householdId, int $limit = 100): array;

    public function find(string $userId, string $householdId, string $eventId): ?EventSummary;

    /** Menyimpan/mencabut tautan acara → aktivitas (kolom events.activity_id). */
    public function linkActivity(string $householdId, string $eventId, ?string $activityId): void;
}
