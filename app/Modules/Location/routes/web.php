<?php

use App\Modules\Location\Http\Controllers\LocationController;
use Illuminate\Support\Facades\Route;

Route::middleware('household')->prefix('location')->name('location.')->group(function () {
    Route::get('/', [LocationController::class, 'index'])->name('index');
    Route::get('/family-data', [LocationController::class, 'familyData'])->middleware('throttle:60,1,loc-family-web')->name('family');
    Route::get('/history', [LocationController::class, 'history'])->name('history');

    Route::post('/consents', [LocationController::class, 'grant'])->middleware('throttle:30,1,loc-consent')->name('consents.store');
    Route::delete('/consents/{permission}', [LocationController::class, 'revoke'])->name('consents.revoke');
    Route::put('/settings', [LocationController::class, 'updateSettings'])->name('settings');

    Route::post('/share', [LocationController::class, 'startShare'])->name('share.start');
    Route::delete('/share', [LocationController::class, 'stopShare'])->name('share.stop');
    Route::post('/ping', [LocationController::class, 'ping'])->middleware('throttle:60,1,loc-ping-web')->name('ping');

    Route::post('/sos', [LocationController::class, 'sos'])->middleware('throttle:10,1,loc-sos-web')->name('sos');
    Route::post('/incidents/{incident}/acknowledge', [LocationController::class, 'acknowledge'])->name('incidents.acknowledge');
    Route::post('/incidents/{incident}/resolve', [LocationController::class, 'resolve'])->name('incidents.resolve');
});
