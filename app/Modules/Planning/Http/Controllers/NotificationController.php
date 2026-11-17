<?php

declare(strict_types=1);

namespace App\Modules\Planning\Http\Controllers;

use App\Modules\Planning\Application\NotificationService;
use App\Modules\Planning\Models\AppNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Notifikasi pribadi. Tidak memerlukan izin peran: semua query dibatasi `user_id` pengguna sendiri,
 * sehingga notifikasi pengguna lain tidak pernah dapat dibaca/diubah (dicoba → 404).
 */
final class NotificationController
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function index(Request $request): View
    {
        $userId = (string) $request->user()->id;
        $onlyUnread = $request->boolean('unread');

        $items = AppNotification::query()->where('user_id', $userId)
            ->when($onlyUnread, fn ($q) => $q->whereNull('read_at'))
            ->latest('created_at')->paginate(20)->withQueryString();

        return view('planning::notifications.index', [
            'items' => $items,
            'unread' => $this->notifications->unreadCount($userId),
            'onlyUnread' => $onlyUnread,
            'emailEnabled' => $this->notifications->emailEnabled($userId),
        ]);
    }

    public function read(Request $request, string $notification): RedirectResponse
    {
        $userId = (string) $request->user()->id;
        $model = AppNotification::query()->where('user_id', $userId)->whereKey($notification)->firstOrFail();
        $this->notifications->markRead($userId, $model->id);

        $target = $model->safeUrl();

        return $target !== null && $request->boolean('open') ? redirect()->to($target) : back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        $this->notifications->markAllRead((string) $request->user()->id);

        return back()->with('status', 'Semua notifikasi ditandai sudah dibaca.');
    }

    public function preferences(Request $request): RedirectResponse
    {
        $this->notifications->setEmailEnabled((string) $request->user()->id, $request->boolean('email_enabled'));

        return back()->with('status', 'Preferensi notifikasi disimpan.');
    }
}
