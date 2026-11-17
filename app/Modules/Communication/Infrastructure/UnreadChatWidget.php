<?php

declare(strict_types=1);

namespace App\Modules\Communication\Infrastructure;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Communication\Application\MessageService;
use App\Shared\Support\DashboardWidget;

/** Widget dasbor: jumlah pesan obrolan belum dibaca. Tidak menampilkan isi pesan. */
final class UnreadChatWidget implements DashboardWidget
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly MessageService $messages,
    ) {}

    public function order(): int
    {
        return 50;
    }

    public function render(string $householdId, string $userId): ?string
    {
        if (! $this->authorizer->allows($userId, 'chat.use', ResourceContext::household($householdId))) {
            return null;
        }
        $unread = $this->messages->totalUnread($userId, $householdId);
        if ($unread === 0) {
            return null;
        }

        return view('communication::widgets.unread', ['unread' => $unread])->render();
    }
}
