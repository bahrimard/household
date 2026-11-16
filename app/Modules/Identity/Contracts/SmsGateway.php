<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

/** Port pengiriman SMS/WhatsApp untuk verifikasi telepon. Adapter default hanya menulis ke log. */
interface SmsGateway
{
    public function send(string $phone, string $message): void;
}
