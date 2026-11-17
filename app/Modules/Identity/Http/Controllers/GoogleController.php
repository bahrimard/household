<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Application\GoogleLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

final class GoogleController
{
    public function redirect(Request $request, GoogleLogin $google): RedirectResponse
    {
        abort_unless($google->enabled(), 404);
        $state = Str::random(40);
        $request->session()->put('google_oauth_state', $state);

        return redirect()->away($google->authorizationUrl($state));
    }

    public function callback(Request $request, GoogleLogin $google, Auditor $auditor): RedirectResponse
    {
        abort_unless($google->enabled(), 404);

        $expected = (string) $request->session()->pull('google_oauth_state');
        if ($expected === '' || ! hash_equals($expected, (string) $request->query('state'))) {
            return redirect()->route('login')->withErrors(['email' => 'Sesi login Google tidak valid.']);
        }
        if ($request->query('error') || ! $request->query('code')) {
            return redirect()->route('login')->withErrors(['email' => 'Login Google dibatalkan.']);
        }

        try {
            $user = $google->userFromCode((string) $request->query('code'));
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('login')->withErrors(['email' => 'Login Google gagal.']);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        $auditor->record('auth.login_google', null, 'user', $user->id, [], $user->id);

        return redirect()->intended(route('dashboard'));
    }
}
