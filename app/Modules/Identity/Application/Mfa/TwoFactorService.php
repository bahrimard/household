<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Mfa;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Application\Credentials;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TwoFactorService
{
    public function __construct(private readonly Auditor $auditor) {}

    /** Mulai pendaftaran: simpan rahasia (belum aktif sampai dikonfirmasi). */
    public function begin(User $user): string
    {
        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();

        return $secret;
    }

    /** @return list<string> kode pemulihan sekali pakai (ditampilkan sekali saja) */
    public function confirm(User $user, string $code): array
    {
        if ($user->two_factor_secret === null || ! Totp::verify($user->two_factor_secret, $code)) {
            throw ValidationException::withMessages(['code' => 'Kode verifikasi salah.']);
        }

        $codes = $this->newRecoveryCodes();
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $this->hashed($codes)])->save();
        $this->auditor->record('mfa.enabled', null, 'user', $user->id, [], $user->id);

        return $codes;
    }

    public function disable(User $user, string $password): void
    {
        if (! Credentials::confirms($user, $password)) {
            throw ValidationException::withMessages(['password' => Credentials::confirmationError($user)]);
        }

        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        $this->auditor->record('mfa.disabled', null, 'user', $user->id, [], $user->id);
    }

    /** Terima kode TOTP atau kode pemulihan (sekali pakai). */
    public function verifyChallenge(User $user, string $code): bool
    {
        $code = trim($code);
        if ($user->two_factor_secret !== null && Totp::verify($user->two_factor_secret, $code)) {
            return true;
        }

        $stored = $user->two_factor_recovery_codes ?? [];
        foreach ($stored as $i => $hash) {
            if (Hash::check($code, $hash)) {
                unset($stored[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($stored)])->save();
                $this->auditor->record('mfa.recovery_code_used', null, 'user', $user->id, [], $user->id);

                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function newRecoveryCodes(): array
    {
        return collect(range(1, 8))->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))->all();
    }

    /** @param  list<string>  $codes
     * @return list<string> */
    private function hashed(array $codes): array
    {
        return array_map(fn (string $c) => Hash::make($c), $codes);
    }
}
