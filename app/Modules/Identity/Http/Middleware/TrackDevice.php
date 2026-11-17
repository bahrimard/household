<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Application\DeviceRegistry;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/** Mencatat perangkat sesi web; perangkat yang dicabut langsung dikeluarkan dari sesi. */
final class TrackDevice
{
    public function __construct(private readonly DeviceRegistry $devices) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! method_exists($user, 'devices')) {
            return $next($request);
        }

        // Akun yang sudah dihapus atau ditangguhkan tidak boleh melanjutkan sesi web yang masih terbuka.
        if (isset($user->status) && in_array($user->status, ['deleted', 'suspended'], true)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'Akun ini tidak lagi aktif.']);
        }

        $device = $this->devices->touch($user, $request);
        if ($device === null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'Perangkat ini telah dicabut. Silakan masuk kembali.']);
        }

        $response = $next($request);
        if ($request->cookie(DeviceRegistry::COOKIE) !== $device->id) {
            $response->headers->setCookie(Cookie::make(DeviceRegistry::COOKIE, $device->id, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'lax'));
        }

        return $response;
    }
}
