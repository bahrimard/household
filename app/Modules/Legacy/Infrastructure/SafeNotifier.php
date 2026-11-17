<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Infrastructure;

use App\Modules\Planning\Contracts\Notifier;
use Throwable;

/**
 * Pembungkus Notifier modul Planning. Notifikasi bersifat pelengkap: bila modul belum tersedia atau gagal,
 * alur utama (akses darurat, berbagi dokumen) tidak boleh ikut gagal. Isi notifikasi tidak pernah memuat isi dokumen/wasiat.
 */
final class SafeNotifier
{
    /** @param  array<string, mixed>  $data */
    public function notify(string $userId, string $type, string $title, string $body, array $data = [], ?string $householdId = null, ?string $url = null): void
    {
        if (! app()->bound(Notifier::class)) {
            return;
        }

        try {
            app(Notifier::class)->notify($userId, $type, $title, $body, $data, $householdId, $url);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
