<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

/**
 * Memilih adapter nyata atau palsu per pengguna: adapter nyata HANYA bila kredensial Google dikonfigurasi
 * DAN pengguna sudah menghubungkan akunnya dengan scope yang dibutuhkan; selain itu adapter palsu.
 */
final class GatewaySelector
{
    public function __construct(private readonly GoogleCredentials $credentials, private readonly ConnectionStore $store) {}

    public function useReal(string $userId, string $requiredScope): bool
    {
        return $this->credentials->configured() && $this->store->hasScope($userId, $requiredScope);
    }
}
