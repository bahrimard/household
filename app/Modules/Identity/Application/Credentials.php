<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class Credentials
{
    private static ?string $dummy = null;

    /**
     * Hash palsu yang valid untuk dibandingkan saat email tidak ditemukan, supaya waktu respons
     * login tidak membedakan email terdaftar dan tidak terdaftar (mitigasi enumerasi akun).
     */
    public static function dummyHash(): string
    {
        return self::$dummy ??= Hash::make(Str::random(40));
    }
}
