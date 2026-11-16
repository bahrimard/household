<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Contracts\SmsGateway;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Verifikasi nomor telepon opsional (PRD §4.1) lewat kode 6 digit. */
final class PhoneVerifier
{
    private const TTL_MINUTES = 10;

    public function __construct(private readonly SmsGateway $sms) {}

    public function start(User $user, string $phone): void
    {
        $phone = preg_replace('/[^\d+]/', '', $phone) ?? '';
        if (! preg_match('/^\+?\d{8,15}$/', $phone)) {
            throw ValidationException::withMessages(['phone' => 'Nomor telepon tidak valid.']);
        }
        if (RateLimiter::tooManyAttempts('phone-send:'.$user->id, 3)) {
            throw ValidationException::withMessages(['phone' => 'Terlalu sering meminta kode. Coba lagi nanti.']);
        }
        RateLimiter::hit('phone-send:'.$user->id, 600);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put('phone-verify:'.$user->id, ['phone' => $phone, 'hash' => Hash::make($code)], now()->addMinutes(self::TTL_MINUTES));
        $this->sms->send($phone, "Kode verifikasi Family Household: {$code}. Berlaku ".self::TTL_MINUTES.' menit.');
    }

    public function confirm(User $user, string $code): void
    {
        $key = 'phone-verify-attempt:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => 'Terlalu banyak percobaan.']);
        }
        RateLimiter::hit($key, 600);

        $pending = Cache::get('phone-verify:'.$user->id);
        if (! is_array($pending) || ! Hash::check(trim($code), $pending['hash'])) {
            throw ValidationException::withMessages(['code' => 'Kode salah atau kedaluwarsa.']);
        }

        $user->forceFill(['phone' => $pending['phone'], 'phone_verified_at' => now()])->save();
        Cache::forget('phone-verify:'.$user->id);
        RateLimiter::clear($key);
    }
}
