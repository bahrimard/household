<?php

use App\Modules\Reporting\Http\Controllers\HealthController;
use App\Modules\Reporting\Http\Controllers\IntegrationsController;
use App\Modules\Reporting\Http\Controllers\ReportsController;
use App\Modules\Reporting\Http\Controllers\SearchController;
use App\Modules\Reporting\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

// Pemeriksaan kesehatan untuk monitoring (tanpa login, tanpa detail sensitif).
Route::get('/health', HealthController::class)->middleware('throttle:60,1,health')->name('health');

Route::middleware('household')->group(function () {
    Route::get('/search', [SearchController::class, 'index'])->middleware('throttle:60,1,search')->name('search.index');

    Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');
    Route::post('/reports/saved', [ReportsController::class, 'store'])->name('reports.saved.store');
    Route::get('/reports/saved/{definition}', [ReportsController::class, 'show'])->name('reports.saved.show');
    Route::delete('/reports/saved/{definition}', [ReportsController::class, 'destroy'])->name('reports.saved.destroy');
});

Route::middleware(['auth', 'verified'])->prefix('settings')->group(function () {
    Route::get('/', [SettingsController::class, 'index'])->name('settings.index');

    Route::get('/integrations', [IntegrationsController::class, 'index'])->name('settings.integrations');
    Route::post('/integrations/google/connect', [IntegrationsController::class, 'connect'])->middleware('throttle:10,1,google-connect')->name('integrations.google.connect');
    Route::get('/integrations/google/callback', [IntegrationsController::class, 'callback'])->middleware('throttle:20,1,google-callback')->name('integrations.google.callback');
    Route::delete('/integrations/google', [IntegrationsController::class, 'disconnect'])->name('integrations.google.disconnect');
});
