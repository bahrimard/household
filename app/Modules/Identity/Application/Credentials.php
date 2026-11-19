<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class Credentials
{
    private static ?string $dummy = null;

    /**
     * Konfirmasi untuk aksi sensitif. Akun dengan kata sandi: kata sandi harus cocok. Akun yang hanya masuk lewat
     * Google (tanpa kata sandi): pengguna mengetik email akunnya sebagai pengganti.
     */
    public static function confirms(User $user, string $input): bool
    {
        if ($user->password === null) {
            return mb_strtolower(trim($input)) === mb_strtolower($user->email);
        }

        return Hash::check($input, $user->password);
    }

    public static function confirmationError(User $user): string
    {
        return $user->password === null ? 'Email konfirmasi tidak cocok dengan email akun Anda.' : 'Kata sandi salah.';
    }

    /**
     * Hash palsu yang valid untuk dibandingkan saat email tidak ditemukan, supaya waktu respons
     * login tidak membedakan email terdaftar dan tidak terdaftar (mitigasi enumerasi akun).
     */
    public static function dummyHash(): string
    {
        return self::$dummy ??= Hash::make(Str::random(40));
    }
}
