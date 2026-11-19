<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\InvitationGateway;
use App\Modules\Identity\Application\GoogleLogin;
use App\Modules\Identity\Application\InvitationJoiner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * Masuk, daftar, dan bergabung ke rumah tangga dengan satu klik Google. Akun dibuat otomatis pada login pertama.
 * Bila datang dari tautan undangan, akun Google harus beremail sama dengan undangan; hasilnya langsung bergabung.
 */
final class GoogleController
{
    private const INVITATION_SESSION = 'google_oauth_invitation';

    public function redirect(Request $request, GoogleLogin $google, InvitationGateway $invitations): RedirectResponse
    {
        abort_unless($google->enabled(), 404);

        $loginHint = null;
        $request->session()->forget(self::INVITATION_SESSION);
        $token = $this->invitationToken($request->query('invitation'));
        if ($token !== null) {
            $preview = $invitations->preview($token);
            if ($preview === null || ! $preview->isPending()) {
                return redirect()->route('invitations.show', $token);
            }
            $loginHint = $preview->email;
            $request->session()->put(self::INVITATION_SESSION, ['token' => $token, 'confirm' => $request->boolean('confirm_relationship')]);
        }

        $state = Str::random(40);
        $request->session()->put('google_oauth_state', $state);

        return redirect()->away($google->authorizationUrl($state, $loginHint));
    }

    public function callback(Request $request, GoogleLogin $google, InvitationGateway $invitations, InvitationJoiner $joiner, Auditor $auditor): RedirectResponse
    {
        abort_unless($google->enabled(), 404);

        $invitation = $request->session()->pull(self::INVITATION_SESSION);
        $expected = (string) $request->session()->pull('google_oauth_state');
        if ($expected === '' || ! hash_equals($expected, (string) $request->query('state'))) {
            return $this->failed($invitation, 'Sesi login Google tidak valid.');
        }
        if ($request->query('error') || ! $request->query('code')) {
            return $this->failed($invitation, 'Login Google dibatalkan.');
        }

        try {
            $identity = $google->identityFromCode((string) $request->query('code'));

            if (is_array($invitation)) {
                $preview = $invitations->preview((string) $invitation['token']);
                if ($preview === null || ! $preview->isPending()) {
                    return redirect()->route('invitations.show', $invitation['token'])
                        ->withErrors(['invitation' => 'Undangan tidak berlaku lagi. Minta undangan baru kepada pengundang.']);
                }
                // Undangan hanya untuk pemilik email tujuan: tolak sebelum membuat akun atau masuk.
                if ($preview->email !== $identity->email) {
                    return redirect()->route('invitations.show', $invitation['token'])->withErrors([
                        'google' => "Akun Google {$identity->email} berbeda dengan email undangan ({$preview->email}). Pilih akun Google yang sesuai.",
                    ]);
                }
            }

            $user = $google->userFor($identity);
        } catch (Throwable $e) {
            report($e);

            return $this->failed($invitation, 'Login Google gagal.');
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        $auditor->record('auth.login_google', null, 'user', $user->id, [], $user->id);

        if (is_array($invitation)) {
            if ($user->wasRecentlyCreated) {
                $auditor->record('auth.registered_via_invitation', null, 'user', $user->id, ['provider' => 'google'], $user->id);
            }
            $result = $joiner->join($user, (string) $invitation['token'], (bool) $invitation['confirm']);

            return $result['joined']
                ? redirect()->route('dashboard')->with('status', $result['message'])
                : redirect()->intended(route('dashboard'))->with('status', $result['message']);
        }

        return redirect()->intended(route('dashboard'));
    }

    /** Kembali ke tautan undangan bila berasal dari sana, selain itu ke halaman masuk. */
    private function failed(mixed $invitation, string $message): RedirectResponse
    {
        return is_array($invitation)
            ? redirect()->route('invitations.show', $invitation['token'])->withErrors(['google' => $message])
            : redirect()->route('login')->withErrors(['email' => $message]);
    }

    private function invitationToken(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9]{48}$/', $value) === 1 ? $value : null;
    }
}
