<?php

declare(strict_types=1);

namespace App\Modules\Planning\Application;

use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Planning\Contracts\Notifier;
use App\Modules\Planning\Contracts\UnreadNotificationCounter;
use App\Modules\Planning\Mail\NotificationMail;
use App\Modules\Planning\Models\AppNotification;
use App\Modules\Planning\Models\PlanningUserSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Implementasi Notifier: simpan ke tabel `notifications`; kirim email lewat antrean hanya bila pengguna
 * mengaktifkannya di preferensi. Kegagalan email tidak pernah menggagalkan pemanggil (mis. SOS/darurat).
 */
final class NotificationService implements Notifier, UnreadNotificationCounter
{
    public function __construct(private readonly UserDirectory $users) {}

    public function notify(string $userId, string $type, string $title, string $body, array $data = [], ?string $householdId = null, ?string $url = null): void
    {
        $user = $this->users->find($userId);
        if ($user === null || ! $user->isActive()) {
            return;
        }

        $notification = AppNotification::query()->create([
            'user_id' => $userId,
            'household_id' => $householdId,
            'type' => mb_substr($type, 0, 100),
            'title' => mb_substr($title, 0, 255),
            'body' => $body,
            'data' => $data === [] ? null : $data,
            'url' => $url === null ? null : mb_substr($url, 0, 500),
        ]);

        if ($this->emailEnabled($userId)) {
            try {
                $link = $notification->safeUrl();
                Mail::to($user->email)->queue(new NotificationMail($title, $body, $link === null ? null : url($link)));
            } catch (Throwable $e) {
                Log::warning('Email notifikasi gagal diantrekan', ['user_id' => $userId, 'error' => $e::class]);
            }
        }
    }

    public function emailEnabled(string $userId): bool
    {
        return (bool) PlanningUserSetting::query()->whereKey($userId)->value('email_enabled');
    }

    public function setEmailEnabled(string $userId, bool $enabled): void
    {
        PlanningUserSetting::query()->updateOrCreate(['user_id' => $userId], ['email_enabled' => $enabled]);
    }

    public function unreadCount(string $userId): int
    {
        return AppNotification::query()->where('user_id', $userId)->whereNull('read_at')->count();
    }

    /** Hanya notifikasi milik pengguna sendiri. */
    public function markRead(string $userId, string $notificationId): bool
    {
        return AppNotification::query()->where('user_id', $userId)->whereKey($notificationId)->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]) > 0;
    }

    public function markAllRead(string $userId): int
    {
        return AppNotification::query()->where('user_id', $userId)->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);
    }
}
