<?php

declare(strict_types=1);

namespace App\Modules\Identity\Events;

/** Dipancarkan setelah akun dianonimkan; modul lain membersihkan data pribadi miliknya. */
final readonly class UserAnonymized
{
    public function __construct(public string $userId) {}
}
