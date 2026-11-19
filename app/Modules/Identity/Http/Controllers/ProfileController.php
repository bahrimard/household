<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Application\AccountLifecycle;
use App\Modules\Identity\Application\DeviceRegistry;
use App\Modules\Identity\Application\Mfa\Totp;
use App\Modules\Identity\Application\Mfa\TwoFactorService;
use App\Modules\Identity\Application\PhoneVerifier;
use App\Modules\Identity\Models\UserProfile;
use App\Modules\Reference\Contracts\ReferenceLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Pengaturan akun: profil, kata sandi, MFA, telepon, perangkat, ekspor & penghapusan data. */
final class ProfileController
{
    public function __construct(
        private readonly Auditor $auditor,
        private readonly TwoFactorService $twoFactor,
        private readonly DeviceRegistry $devices,
        private readonly ReferenceLookup $reference,
    ) {}

    public function show(Request $request): View
    {
        $user = $request->user();
        $secret = $user->two_factor_secret !== null && ! $user->hasTwoFactorEnabled() ? $user->two_factor_secret : null;

        return view('identity::profile.show', [
            'user' => $user,
            'profile' => UserProfile::query()->find($user->id),
            'devices' => $user->devices()->whereNull('revoked_at')->orderByDesc('last_seen_at')->get(),
            'currentDevice' => (string) $request->cookie(DeviceRegistry::COOKIE),
            'mfaSecret' => $secret,
            'mfaUri' => $secret ? Totp::uri($secret, $user->email, (string) config('app.name')) : null,
            'recoveryCodes' => session('recovery_codes'),
            'languages' => collect($this->reference->languages(supportedOnly: true))->mapWithKeys(fn ($l) => [$l->alpha2 => $l->nameId])->all(),
            'genders' => $this->reference->valueOptions(ReferenceLookup::SET_GENDER),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'display_name' => ['nullable', 'string', 'max:80'],
            'birth_date' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(array_keys($this->reference->valueOptions(ReferenceLookup::SET_GENDER)))],
            'locale' => ['required', Rule::in(array_map(fn ($l) => $l->alpha2, $this->reference->languages(supportedOnly: true)))],
            'timezone' => ['required', 'timezone:all', function (string $attribute, mixed $value, \Closure $fail) use ($user) {
                if ($value !== $user->timezone && ! $this->reference->timezoneExists((string) $value)) {
                    $fail('Zona waktu tidak ada pada daftar zona waktu IANA.');
                }
            }],
            'share_birth_date' => ['sometimes', 'boolean'],
            'share_phone' => ['sometimes', 'boolean'],
        ]);

        $user->forceFill(['name' => $data['name'], 'locale' => $data['locale'], 'timezone' => $data['timezone']])->save();
        UserProfile::query()->updateOrCreate(['user_id' => $user->id], [
            'display_name' => $data['display_name'] ?? null,
            'birth_date' => $data['birth_date'] ?? null,
            'gender' => $data['gender'] ?? null,
            // Field sensitif tidak terlihat anggota lain kecuali dicentang eksplisit.
            'privacy' => ['birth_date' => $request->boolean('share_birth_date'), 'phone' => $request->boolean('share_phone')],
        ]);
        $this->auditor->record('profile.updated', null, 'user', $user->id);

        return back()->with('status', 'Profil diperbarui.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $user = $request->user();
        // Akun yang daftar lewat Google belum punya kata sandi: boleh mengaturnya tanpa kata sandi lama.
        $hasPassword = $user->password !== null;
        $request->validate($hasPassword ? [
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', 'different:current_password', AuthController::passwordRule()],
        ] : [
            'password' => ['required', 'confirmed', AuthController::passwordRule()],
        ]);
        if ($hasPassword && ! Hash::check((string) $request->input('current_password'), $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Kata sandi saat ini salah.']);
        }

        $user->forceFill(['password' => $request->input('password')])->save();
        // Cabut sesi/token di perangkat lain.
        $this->devices->revokeOthers($user, (string) $request->cookie(DeviceRegistry::COOKIE) ?: null);
        $this->auditor->record($hasPassword ? 'auth.password_changed' : 'auth.password_set', null, 'user', $user->id);

        return back()->with('status', $hasPassword ? 'Kata sandi diubah; perangkat lain telah dikeluarkan.' : 'Kata sandi diatur. Sekarang Anda bisa masuk dengan email dan kata sandi, selain Google.');
    }

    public function revokeDevice(Request $request, string $device): RedirectResponse
    {
        $this->devices->revoke($request->user(), $device);

        return back()->with('status', 'Perangkat dicabut.');
    }

    public function startTwoFactor(Request $request): RedirectResponse
    {
        $this->twoFactor->begin($request->user());

        return back();
    }

    public function confirmTwoFactor(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:12']]);
        $codes = $this->twoFactor->confirm($request->user(), (string) $request->input('code'));

        return back()->with('recovery_codes', $codes)->with('status', 'Autentikasi dua langkah aktif. Simpan kode pemulihan Anda.');
    }

    public function disableTwoFactor(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string']]);
        $this->twoFactor->disable($request->user(), (string) $request->input('password'));

        return back()->with('status', 'Autentikasi dua langkah dinonaktifkan.');
    }

    public function sendPhoneCode(Request $request, PhoneVerifier $verifier): RedirectResponse
    {
        $request->validate(['phone' => ['required', 'string', 'max:32']]);
        $verifier->start($request->user(), (string) $request->input('phone'));

        return back()->with('status', 'Kode verifikasi dikirim.');
    }

    public function confirmPhone(Request $request, PhoneVerifier $verifier): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:12']]);
        $verifier->confirm($request->user(), (string) $request->input('code'));

        return back()->with('status', 'Nomor telepon terverifikasi.');
    }

    public function export(Request $request, AccountLifecycle $lifecycle): JsonResponse
    {
        return response()->json($lifecycle->export($request->user()), 200, [
            'Content-Disposition' => 'attachment; filename="data-saya.json"',
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    public function requestDeletion(Request $request, AccountLifecycle $lifecycle): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string']]);
        $lifecycle->requestDeletion($request->user(), (string) $request->input('password'));

        return back()->with('status', 'Penghapusan akun dijadwalkan. Anda bisa membatalkannya dalam '.AccountLifecycle::GRACE_DAYS.' hari.');
    }

    public function cancelDeletion(Request $request, AccountLifecycle $lifecycle): RedirectResponse
    {
        $lifecycle->cancelDeletion($request->user());

        return back()->with('status', 'Penghapusan akun dibatalkan.');
    }
}
