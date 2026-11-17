<?php

declare(strict_types=1);

namespace App\Shared\Domain;

use RuntimeException;

/**
 * Pelanggaran aturan bisnis yang aman ditampilkan ke pengguna (mis. "jurnal tidak seimbang").
 * Web → kembali dengan pesan error; JSON → 422.
 */
class DomainRuleViolation extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}
