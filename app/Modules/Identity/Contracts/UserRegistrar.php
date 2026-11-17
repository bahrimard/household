<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Data\UserView;

/** Pembuatan akun oleh modul lain (mis. akun anak yang dikelola wali, PRD §5.6). */
interface UserRegistrar
{
    /** Buat akun anak yang dikelola oleh wali; email dianggap terverifikasi oleh wali. */
    public function registerManaged(string $name, string $email, string $password, string $guardianUserId): UserView;
}
