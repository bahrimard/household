<?php

declare(strict_types=1);

namespace App\Modules\Identity\Events;

/**
 * Dipancarkan setelah akun dianonimkan; modul lain membersihkan data pribadi miliknya.
 * `formerEmail` adalah email sebelum dianonimkan (hanya untuk mencocokkan data yang disimpan per alamat email,
 * mis. undangan; jangan disimpan atau dicatat).
 */
final readonly class UserAnonymized
{
    public function __construct(public string $userId, public ?string $formerEmail = null) {}
}
