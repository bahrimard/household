<?php

declare(strict_types=1);

namespace App\Shared\Support;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;

/**
 * Dasar semua service provider modul. Menemukan sendiri migrasi, rute, view, dan terjemahan
 * di folder modul, sehingga modul baru tidak perlu mengubah file pusat.
 *
 * Struktur modul:
 *   Database/migrations, routes/web.php, routes/api.php, Resources/views, Resources/lang
 */
abstract class ModuleProvider extends ServiceProvider
{
    /** Nama modul (namespace view dan label), mis. "Accounting". */
    abstract protected function module(): string;

    public function boot(): void
    {
        $dir = $this->moduleDir();

        if (is_dir($dir.'/Database/migrations')) {
            $this->loadMigrationsFrom($dir.'/Database/migrations');
        }

        if (is_dir($dir.'/Resources/views')) {
            $this->loadViewsFrom($dir.'/Resources/views', strtolower($this->module()));
        }

        if (is_dir($dir.'/Resources/lang')) {
            $this->loadTranslationsFrom($dir.'/Resources/lang', strtolower($this->module()));
        }

        if (! $this->app->routesAreCached()) {
            if (is_file($dir.'/routes/web.php')) {
                Route::middleware('web')->group($dir.'/routes/web.php');
            }
            if (is_file($dir.'/routes/api.php')) {
                Route::middleware('api')->prefix('api/v1')->group($dir.'/routes/api.php');
            }
        }

        $this->bootModule();
    }

    /** Titik masuk untuk modul: daftarkan navigasi, event listener, scheduler, dll. */
    protected function bootModule(): void {}

    protected function moduleDir(): string
    {
        return dirname((string) (new ReflectionClass($this))->getFileName());
    }
}
