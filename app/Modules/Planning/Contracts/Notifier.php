<?php

declare(strict_types=1);

namespace App\Modules\Planning\Contracts;

/**
 * Notifikasi dalam aplikasi (+ email bila pengguna mengaktifkannya). Diimplementasikan modul Planning,
 * dipakai modul lain (Legacy, Location, Communication, Media). Implementasi menyimpan ke tabel `notifications`.
 */
interface Notifier
{
    /**
     * @param  string  $type  kunci stabil, mis. 'legacy.emergency_requested', 'location.sos'
     * @param  array<string, mixed>  $data  data tambahan (jangan berisi rahasia)
     */
    public function notify(string $userId, string $type, string $title, string $body, array $data = [], ?string $householdId = null, ?string $url = null): void;
}
