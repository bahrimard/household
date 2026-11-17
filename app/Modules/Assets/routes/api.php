<?php

use App\Modules\Assets\Http\Controllers\Api\AssetController;
use Illuminate\Support\Facades\Route;

// /api/v1/assets/... : token Sanctum + rumah tangga aktif lewat header X-Household-Id.
Route::middleware('household.api')->prefix('assets')->name('api.assets.')->whereUuid(['asset'])->group(function () {
    Route::get('/', [AssetController::class, 'index'])->name('index');
    Route::post('/', [AssetController::class, 'store'])->name('store');
    Route::post('/from-transaction', [AssetController::class, 'register'])->name('register');
    Route::get('/{asset}', [AssetController::class, 'show'])->name('show');
    Route::get('/{asset}/schedule', [AssetController::class, 'schedule'])->name('schedule');
    Route::get('/{asset}/price-advice', [AssetController::class, 'priceAdvice'])->name('price-advice');
    Route::post('/{asset}/dispose', [AssetController::class, 'dispose'])->name('dispose');
    Route::post('/{asset}/valuations', [AssetController::class, 'valuation'])->name('valuations.store');
});
