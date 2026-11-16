<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure;

use App\Modules\Identity\Contracts\SmsGateway;
use Illuminate\Support\Facades\Log;

/** Adapter default: tidak mengirim SMS sungguhan. Ganti dengan adapter penyedia SMS di produksi. */
final class LogSmsGateway implements SmsGateway
{
    public function send(string $phone, string $message): void
    {
        Log::info('SMS (adapter log) ke '.substr($phone, 0, 4).'****', ['message' => $message]);
    }
}
