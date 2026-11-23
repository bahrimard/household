<?php

use App\Modules\Reference\Http\Controllers\ReferenceController;
use App\Modules\Reference\Http\Controllers\RegionController;
use Illuminate\Support\Facades\Route;

// Fitur tingkat akun (tidak butuh rumah tangga aktif): dropdown wilayah dipakai juga saat membuat rumah tangga.
Route::middleware(['auth', 'verified', 'throttle:120,1'])->prefix('reference')->name('reference.')->group(function () {
    Route::get('/', [ReferenceController::class, 'index'])->name('index');
    Route::get('/regions', [RegionController::class, 'index'])->name('regions.index');
    Route::get('/regions/{code}', [RegionController::class, 'show'])->name('regions.show');
    Route::get('/regions/{code}/postal-codes', [RegionController::class, 'postalCodes'])->name('regions.postal-codes');
    Route::get('/postal-codes/{postal}', [RegionController::class, 'villagesByPostalCode'])->name('postal-codes.villages');
});
