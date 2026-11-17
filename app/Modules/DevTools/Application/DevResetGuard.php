<?php

declare(strict_types=1);

namespace App\Modules\DevTools\Application;

/**
 * Penjaga alat reset: hanya lingkungan lokal berdebug yang diakses lewat host lokal.
 * Fungsi murni agar mudah diuji; semua masukan dilewatkan dari luar.
 */
final class DevResetGuard
{
    public static function allowed(string $environment, bool $debug, string $host): bool
    {
        if ($environment !== 'local' || ! $debug) {
            return false;
        }

        $host = strtolower($host);

        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '[::1]'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
    }

    /** Untuk pendaftaran rute/middleware saat boot (belum ada request host: cukup lingkungan dan debug). */
    public static function enabledForEnvironment(string $environment, bool $debug): bool
    {
        return $environment === 'local' && $debug;
    }
}
