<?php

use App\Modules\Identity\Http\Controllers\ApiTokenController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/token', [ApiTokenController::class, 'store'])->middleware('throttle:20,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::delete('/auth/token', [ApiTokenController::class, 'destroy']);
    Route::get('/me', [ApiTokenController::class, 'me']);
});
