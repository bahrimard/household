<?php

declare(strict_types=1);

namespace App\Modules\DevTools;

use App\Modules\DevTools\Application\DevResetGuard;
use App\Modules\DevTools\Http\InjectResetButton;
use App\Modules\DevTools\Http\ResetController;
use App\Shared\Support\ModuleProvider;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

/**
 * Alat bantu development SEMENTARA (tombol reset database). Tidak mendaftarkan apa pun di luar APP_ENV=local + APP_DEBUG=true.
 * Hapus folder modul ini setelah testing selesai (lihat README).
 */
final class DevToolsServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'DevTools';
    }

    protected function bootModule(): void
    {
        if (! DevResetGuard::enabledForEnvironment((string) $this->app->environment(), (bool) config('app.debug'))) {
            return;
        }

        Route::middleware('web')->post('/dev/reset', ResetController::class)->name('devtools.reset');
        $this->app->make(Router::class)->pushMiddlewareToGroup('web', InjectResetButton::class);
    }
}
