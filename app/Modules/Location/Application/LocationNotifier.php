<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pembungkus tipis atas kontrak Notifier (dibangun modul Planning). Kegagalan notifikasi tidak boleh
 * menggagalkan aksi keselamatan (mis. SOS), sehingga galat ditangkap dan dilaporkan ke log.
 */
final class LocationNotifier
{
    /** @param  array<string, mixed>  $data  jangan berisi koordinat */
    public function send(string $userId, string $type, string $title, string $body, ?string $householdId, ?string $url = null, array $data = []): bool
    {
        if (! app()->bound(Notifier::class)) {
            Log::warning('Location: Notifier belum terpasang, notifikasi dilewati.', ['type' => $type]);

            return false;
        }

        try {
            app(Notifier::class)->notify($userId, $type, $title, $body, $data, $householdId, $url);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
