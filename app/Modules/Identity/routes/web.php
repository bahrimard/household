<?php

use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\GoogleController;
use App\Modules\Identity\Http\Controllers\PasswordController;
use App\Modules\Identity\Http\Controllers\ProfileController;
use App\Modules\Identity\Http\Controllers\VerificationController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/two-factor', [AuthController::class, 'showChallenge'])->name('two-factor.challenge');
    Route::post('/two-factor', [AuthController::class, 'challenge'])->middleware('throttle:10,1');

    Route::get('/forgot-password', [PasswordController::class, 'showForgot'])->name('password.request');
    Route::post('/forgot-password', [PasswordController::class, 'sendLink'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordController::class, 'showReset'])->name('password.reset');
    Route::post('/reset-password', [PasswordController::class, 'reset'])->middleware('throttle:10,1')->name('password.update');

    Route::get('/auth/google', [GoogleController::class, 'redirect'])->middleware('throttle:20,1')->name('google.redirect');
    Route::get('/auth/google/callback', [GoogleController::class, 'callback'])->middleware('throttle:20,1')->name('google.callback');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/email/verify', [VerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [VerificationController::class, 'verify'])->middleware('signed')->name('verification.verify');
    Route::post('/email/verification-notification', [VerificationController::class, 'resend'])->middleware('throttle:6,1')->name('verification.send');

    Route::prefix('settings/account')->name('account.')->group(function () {
        Route::get('/', [ProfileController::class, 'show'])->name('show');
        Route::put('/', [ProfileController::class, 'update'])->name('update');
        Route::put('/password', [ProfileController::class, 'updatePassword'])->name('password');
        Route::delete('/devices/{device}', [ProfileController::class, 'revokeDevice'])->name('devices.revoke');
        Route::post('/two-factor', [ProfileController::class, 'startTwoFactor'])->name('2fa.start');
        Route::post('/two-factor/confirm', [ProfileController::class, 'confirmTwoFactor'])->name('2fa.confirm');
        Route::delete('/two-factor', [ProfileController::class, 'disableTwoFactor'])->name('2fa.disable');
        Route::post('/phone', [ProfileController::class, 'sendPhoneCode'])->name('phone.send');
        Route::post('/phone/confirm', [ProfileController::class, 'confirmPhone'])->name('phone.confirm');
        Route::get('/export', [ProfileController::class, 'export'])->name('export');
        Route::post('/delete', [ProfileController::class, 'requestDeletion'])->name('delete');
        Route::delete('/delete', [ProfileController::class, 'cancelDeletion'])->name('delete.cancel');
    });
});
