<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

use RuntimeException;
use Throwable;

/**
 * Galat integrasi Google yang aman ditampilkan (tanpa token/isi respons). `status` adalah kode HTTP
 * (0 = jaringan/timeout). `reconnectRequired` = pengguna harus menghubungkan ulang akun Google.
 */
final class GoogleApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly bool $reconnectRequired = false, ?Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
    }
}
