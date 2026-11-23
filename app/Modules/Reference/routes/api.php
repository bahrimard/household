<?php

use App\Modules\Reference\Http\Controllers\ReferenceController;
use App\Modules\Reference\Http\Controllers\RegionController;
use Illuminate\Support\Facades\Route;

// /api/v1/reference/... : token Sanctum, tanpa rumah tangga aktif (data acuan global dan read-only).
Route::middleware(['auth:sanctum', 'verified', 'throttle:120,1'])->prefix('reference')->name('api.reference.')->group(function () {
    Route::get('/regions', [RegionController::class, 'index'])->name('regions.index');
    Route::get('/regions/{code}', [RegionController::class, 'show'])->name('regions.show');
    Route::get('/regions/{code}/postal-codes', [RegionController::class, 'postalCodes'])->name('regions.postal-codes');
    Route::get('/postal-codes/{postal}', [RegionController::class, 'villagesByPostalCode'])->name('postal-codes.villages');
    Route::get('/countries', [ReferenceController::class, 'countries'])->name('countries');
    Route::get('/currencies', [ReferenceController::class, 'currencies'])->name('currencies');
    Route::get('/timezones', [ReferenceController::class, 'timezones'])->name('timezones');
    Route::get('/languages', [ReferenceController::class, 'languages'])->name('languages');
    Route::get('/values/{set}', [ReferenceController::class, 'values'])->name('values');
    Route::get('/datasets', [ReferenceController::class, 'datasets'])->name('datasets');
});
