<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\InvitationGateway;
use App\Modules\Identity\Application\Credentials;
use App\Modules\Identity\Application\Mfa\TwoFactorService;
use App\Modules\Identity\Application\RegisterUser;
use App\Modules\Identity\Models\User;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class AuthController
{
    public function __construct(
        private readonly Auditor $auditor,
        private readonly TwoFactorService $twoFactor,
        private readonly InvitationGateway $invitations,
        private readonly CurrentHousehold $currentHousehold,
    ) {}

    public function showRegister(): View
    {
        return view('identity::auth.register');
    }

    public function register(Request $request, RegisterUser $register): RedirectResponse
    {
        $rawInvitation = $request->input('invitation');
        if (is_string($rawInvitation) && $rawInvitation !== '') {
            return $this->registerViaInvitation($request, $register, $rawInvitation);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'password' => ['required', 'confirmed', self::passwordRule()],
        ]);

        $email = mb_strtolower(trim($data['email']));
        if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
            // Pesan generik agar tidak membocorkan email terdaftar terlalu mudah.
            throw ValidationException::withMessages(['email' => 'Email tidak dapat digunakan untuk pendaftaran.']);
        }

        $user = $register($data['name'], $email, $data['password']);
        $this->loginUser($request, $user, false);

        return redirect()->route('verification.notice');
    }

    public function showLogin(): View
    {
        return view('identity::auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $email = mb_strtolower(trim($credentials['email']));
        $throttleKey = $email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            throw ValidationException::withMessages(['email' => "Terlalu banyak percobaan. Coba lagi dalam {$seconds} detik."]);
        }

        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        // Selalu jalankan satu pemeriksaan hash agar waktu respons tidak membedakan email yang ada/tidak.
        $hash = $user === null ? Credentials::dummyHash() : ($user->password ?? Credentials::dummyHash());
        $valid = Hash::check($credentials['password'], $hash) && $user !== null && $user->password !== null && $user->status === 'active';

        if (! $valid) {
            RateLimiter::hit($throttleKey, 60);
            $this->auditor->record('auth.login_failed', null, 'user', $user?->id, ['email_hash' => hash('sha256', $email)], $user?->id);
            throw ValidationException::withMessages(['email' => 'Email atau kata sandi salah.']);
        }

        RateLimiter::clear($throttleKey);

        $invitation = $this->invitationToken($request);

        if ($user->hasTwoFactorEnabled()) {
            $request->session()->put('2fa', [
                'user_id' => $user->id, 'remember' => $request->boolean('remember'), 'expires' => now()->addMinutes(5)->timestamp,
                'invitation' => $invitation === null ? null : ['token' => $invitation, 'confirm' => $request->boolean('confirm_relationship')],
            ]);

            return redirect()->route('two-factor.challenge');
        }

        $this->loginUser($request, $user, $request->boolean('remember'));

        if ($invitation !== null) {
            return $this->joinInvitation($user, $invitation, $request->boolean('confirm_relationship'));
        }

        return redirect()->intended(route('dashboard'));
    }

    public function showChallenge(Request $request): View|RedirectResponse
    {
        return $this->pendingTwoFactor($request) === null ? redirect()->route('login') : view('identity::auth.two-factor');
    }

    public function challenge(Request $request): RedirectResponse
    {
        $pending = $this->pendingTwoFactor($request);
        if ($pending === null) {
            return redirect()->route('login');
        }

        $request->validate(['code' => ['required', 'string', 'max:32']]);
        $key = '2fa|'.$pending['user_id'].'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => 'Terlalu banyak percobaan. Coba lagi sebentar lagi.']);
        }

        $user = User::query()->findOrFail($pending['user_id']);
        if (! $this->twoFactor->verifyChallenge($user, (string) $request->input('code'))) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['code' => 'Kode verifikasi salah.']);
        }

        RateLimiter::clear($key);
        $request->session()->forget('2fa');
        $this->loginUser($request, $user, (bool) $pending['remember']);

        if (is_array($pending['invitation'] ?? null)) {
            return $this->joinInvitation($user, (string) $pending['invitation']['token'], (bool) ($pending['invitation']['confirm'] ?? false));
        }

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->auditor->record('auth.logout');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public static function passwordRule(): Password
    {
        $rule = Password::min(10)->mixedCase()->numbers();

        return app()->isProduction() ? $rule->uncompromised() : $rule;
    }

    /**
     * Pendaftaran lewat tautan undangan: email berasal dari undangan (bukan dari formulir) dan sudah terbukti milik
     * penerima karena tautan hanya dikirim ke email itu, sehingga langkah verifikasi email dilewati. Langsung
     * masuk dan bergabung dalam satu langkah.
     */
    private function registerViaInvitation(Request $request, RegisterUser $register, string $token): RedirectResponse
    {
        $preview = preg_match('/^[A-Za-z0-9]{48}$/', $token) === 1 ? $this->invitations->preview($token) : null;
        if ($preview === null || ! $preview->isPending()) {
            throw ValidationException::withMessages(['invitation' => 'Undangan tidak berlaku lagi. Minta undangan baru kepada pengundang.']);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'password' => ['required', 'confirmed', self::passwordRule()],
        ]);

        if (User::query()->whereRaw('lower(email) = ?', [$preview->email])->exists()) {
            throw ValidationException::withMessages(['email' => 'Email ini sudah punya akun. Masuk dengan kata sandi Anda untuk bergabung.']);
        }

        $user = $register($data['name'], $preview->email, $data['password'], emailVerified: true);
        $this->loginUser($request, $user, false);
        $this->auditor->record('auth.registered_via_invitation', null, 'user', $user->id, [], $user->id);

        return $this->joinInvitation($user, $token, $request->boolean('confirm_relationship'));
    }

    /** Menerima undangan atas nama pengguna yang baru masuk; kegagalan tidak menggagalkan login. */
    private function joinInvitation(User $user, string $token, bool $confirmRelationship): RedirectResponse
    {
        try {
            $result = $this->invitations->accept($token, (string) $user->id, $user->email, $confirmRelationship);
        } catch (DomainRuleViolation $e) {
            return redirect()->intended(route('dashboard'))->with('status', $e->getMessage());
        }

        if ($result['status'] === 'accepted') {
            $this->currentHousehold->switchTo($result['household_id']);

            return redirect()->route('dashboard')->with('status', 'Selamat datang! Anda sekarang anggota rumah tangga ini.');
        }

        return redirect()->route('dashboard')->with('status', 'Undangan diterima. Menunggu persetujuan pengelola rumah tangga.');
    }

    private function invitationToken(Request $request): ?string
    {
        $token = $request->input('invitation');

        return is_string($token) && preg_match('/^[A-Za-z0-9]{48}$/', $token) === 1 ? $token : null;
    }

    /** @return array{user_id: string, remember: bool, expires: int, invitation?: array{token: string, confirm: bool}|null}|null */
    private function pendingTwoFactor(Request $request): ?array
    {
        $pending = $request->session()->get('2fa');

        return is_array($pending) && ($pending['expires'] ?? 0) >= now()->timestamp ? $pending : null;
    }

    private function loginUser(Request $request, User $user, bool $remember): void
    {
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        $this->auditor->record('auth.login', null, 'user', $user->id, [], $user->id);
    }
}
