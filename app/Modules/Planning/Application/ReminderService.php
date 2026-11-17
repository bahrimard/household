<?php

declare(strict_types=1);

namespace App\Modules\Planning\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Planning\Models\Event;
use App\Modules\Planning\Models\Reminder;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;

/** Pengingat milik pengguna sendiri: relatif terhadap acara (offset menit) atau mandiri (waktu mutlak). */
final class ReminderService
{
    public const MAX_OFFSET_MINUTES = 40320; // 4 minggu

    private const MAX_PER_EVENT = 10;

    public function __construct(
        private readonly CalendarAccess $access,
        private readonly Auditor $auditor,
    ) {}

    public function addToEvent(string $userId, Event $event, int $offsetMinutes, string $channel = 'in_app'): Reminder
    {
        if ($this->access->find($userId, $event->household_id, $event->id) === null) {
            throw new DomainRuleViolation('Acara tidak ditemukan.', 'event');
        }
        $this->assertChannel($channel);
        if ($offsetMinutes < 0 || $offsetMinutes > self::MAX_OFFSET_MINUTES) {
            throw new DomainRuleViolation('Pengingat maksimal 4 minggu sebelum acara.', 'offset_minutes');
        }
        if (Reminder::query()->where('event_id', $event->id)->where('user_id', $userId)->where('status', 'pending')->count() >= self::MAX_PER_EVENT) {
            throw new DomainRuleViolation('Terlalu banyak pengingat untuk acara ini.', 'offset_minutes');
        }
        if (Reminder::query()->where('event_id', $event->id)->where('user_id', $userId)->where('offset_minutes', $offsetMinutes)->where('channel', $channel)->where('status', 'pending')->exists()) {
            throw new DomainRuleViolation('Pengingat yang sama sudah ada.', 'offset_minutes');
        }

        $reminder = Reminder::query()->create([
            'household_id' => $event->household_id, 'event_id' => $event->id, 'user_id' => $userId,
            'offset_minutes' => $offsetMinutes, 'channel' => $channel, 'status' => 'pending',
        ]);
        $this->auditor->record('planning.reminder_created', $event->household_id, 'event', $event->id, ['offset_minutes' => $offsetMinutes, 'channel' => $channel], $userId);

        return $reminder;
    }

    public function addStandalone(string $userId, string $householdId, string $title, CarbonImmutable $remindAt, string $channel = 'in_app'): Reminder
    {
        $this->assertChannel($channel);
        if (trim($title) === '') {
            throw new DomainRuleViolation('Judul pengingat wajib diisi.', 'title');
        }
        if ($remindAt->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            throw new DomainRuleViolation('Waktu pengingat harus di masa depan.', 'remind_at');
        }
        if (! $this->access->canView($userId, $householdId)) {
            throw new DomainRuleViolation('Anda tidak memiliki akses.', 'household');
        }

        $reminder = Reminder::query()->create([
            'household_id' => $householdId, 'user_id' => $userId, 'title' => mb_substr(trim($title), 0, 255),
            'remind_at' => $remindAt->utc(), 'channel' => $channel, 'status' => 'pending',
        ]);
        $this->auditor->record('planning.reminder_created', $householdId, 'reminder', $reminder->id, ['channel' => $channel], $userId);

        return $reminder;
    }

    /** Hanya pemilik pengingat. @return bool true bila ada yang dibatalkan */
    public function remove(string $userId, string $reminderId): bool
    {
        $reminder = Reminder::query()->where('user_id', $userId)->whereKey($reminderId)->first();
        if ($reminder === null) {
            return false;
        }
        $reminder->delete();
        $this->auditor->record('planning.reminder_deleted', $reminder->household_id, 'reminder', $reminder->id, [], $userId);

        return true;
    }

    /** Pengakuan pengingat ("sudah saya lihat"). */
    public function acknowledge(string $userId, string $reminderId): bool
    {
        return Reminder::query()->where('user_id', $userId)->whereKey($reminderId)->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => now(), 'updated_at' => now()]) > 0;
    }

    private function assertChannel(string $channel): void
    {
        if (! in_array($channel, ['in_app', 'email'], true)) {
            throw new DomainRuleViolation('Kanal pengingat tidak valid.', 'channel');
        }
    }
}
