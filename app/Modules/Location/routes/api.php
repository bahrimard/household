<?php

use App\Modules\Location\Http\Controllers\LocationApiController;
use Illuminate\Support\Facades\Route;

// Dipasang di prefiks /api/v1. Konteks rumah tangga: header X-Household-Id.
Route::middleware('household.api')->prefix('location')->group(function () {
    Route::post('/', [LocationApiController::class, 'store'])->middleware('throttle:30,1,loc-ingest');
    Route::get('/family', [LocationApiController::class, 'family'])->middleware('throttle:60,1,loc-family');
    Route::post('/sos', [LocationApiController::class, 'sos'])->middleware('throttle:10,1,loc-sos');
    Route::post('/share', [LocationApiController::class, 'startShare'])->middleware('throttle:20,1,loc-share');
    Route::delete('/share', [LocationApiController::class, 'stopShare'])->middleware('throttle:20,1,loc-share');
});
