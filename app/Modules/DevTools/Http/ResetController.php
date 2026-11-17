<?php

declare(strict_types=1);

namespace App\Modules\DevTools\Http;

use App\Modules\DevTools\Application\DevResetGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/** Mengembalikan database dev ke kondisi segar (tanpa user). SEMENTARA; lihat README modul. */
final class ResetController
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(DevResetGuard::allowed((string) app()->environment(), (bool) config('app.debug'), $request->getHost()), 404);

        set_time_limit(300);

        Artisan::call('migrate:fresh', ['--force' => true]);
        Artisan::call('reference:import-regions');
        Artisan::call('cache:clear');

        // Sesi lama merujuk user yang sudah tidak ada: akhiri dan arahkan ke login.
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')->with('status', 'Database dev di-reset: tidak ada user. Silakan daftar akun baru.');
    }
}
