<?php

declare(strict_types=1);

namespace App\Modules\Planning\Contracts;

/** Jumlah notifikasi belum dibaca (untuk lencana di header aplikasi). */
interface UnreadNotificationCounter
{
    public function unreadCount(string $userId): int;
}
