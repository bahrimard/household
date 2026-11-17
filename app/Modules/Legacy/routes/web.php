<?php

use App\Modules\Legacy\Http\Controllers\DocumentController;
use App\Modules\Legacy\Http\Controllers\LegacyController;
use App\Modules\Legacy\Http\Controllers\WillController;
use Illuminate\Support\Facades\Route;

Route::middleware('household')->group(function () {
    // Dokumen (berkas terenkripsi; unduh lewat controller berotorisasi + audit)
    Route::get('/documents', [DocumentController::class, 'index'])->name('documents.index');
    Route::get('/documents/create', [DocumentController::class, 'create'])->name('documents.create');
    Route::post('/documents', [DocumentController::class, 'store'])->middleware('throttle:30,1')->name('documents.store');
    Route::get('/documents/{document}', [DocumentController::class, 'show'])->whereUuid('document')->name('documents.show');
    Route::put('/documents/{document}', [DocumentController::class, 'update'])->whereUuid('document')->name('documents.update');
    Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])->whereUuid('document')->name('documents.destroy');
    Route::post('/documents/{document}/versions', [DocumentController::class, 'storeVersion'])->whereUuid('document')->middleware('throttle:30,1')->name('documents.versions.store');
    Route::get('/documents/{document}/versions/{version}/download', [DocumentController::class, 'download'])->whereUuid(['document', 'version'])->middleware('throttle:60,1')->name('documents.download');
    Route::post('/documents/{document}/shares', [DocumentController::class, 'share'])->whereUuid('document')->name('documents.share');
    Route::delete('/documents/{document}/shares/{policy}', [DocumentController::class, 'revokeShare'])->whereUuid(['document', 'policy'])->name('documents.share.revoke');

    // Wasiat (hanya pemilik + penerima akses darurat aktif)
    Route::get('/will', [WillController::class, 'index'])->name('will.index');
    Route::get('/will/create', [WillController::class, 'create'])->name('will.create');
    Route::post('/will', [WillController::class, 'store'])->name('will.store');
    Route::get('/will/{will}', [WillController::class, 'show'])->whereUuid('will')->name('will.show');
    Route::post('/will/{will}/versions', [WillController::class, 'storeVersion'])->whereUuid('will')->name('will.versions.store');
    Route::post('/will/{will}/activate', [WillController::class, 'activate'])->whereUuid('will')->name('will.activate');
    Route::post('/will/{will}/revoke', [WillController::class, 'revoke'])->whereUuid('will')->name('will.revoke');
    Route::put('/will/{will}/legacy-shareable', [WillController::class, 'legacyShareable'])->whereUuid('will')->name('will.legacy');

    // Akses darurat & arsip warisan
    Route::get('/legacy', [LegacyController::class, 'index'])->name('legacy.index');
    Route::get('/legacy/trail', [LegacyController::class, 'trail'])->name('legacy.trail');
    Route::get('/legacy/archive', [LegacyController::class, 'archive'])->name('legacy.archive');
    Route::post('/legacy/contacts', [LegacyController::class, 'storeContact'])->name('legacy.contacts.store');
    Route::delete('/legacy/contacts/{contact}', [LegacyController::class, 'revokeContact'])->whereUuid('contact')->name('legacy.contacts.revoke');
    Route::post('/legacy/requests', [LegacyController::class, 'requestAccess'])->middleware('throttle:10,1')->name('legacy.requests.store');
    Route::post('/legacy/requests/{emergency}/deny', [LegacyController::class, 'deny'])->whereUuid('emergency')->name('legacy.requests.deny');
    Route::post('/legacy/requests/{emergency}/approve', [LegacyController::class, 'approve'])->whereUuid('emergency')->name('legacy.requests.approve');
    Route::post('/legacy/requests/{emergency}/cancel', [LegacyController::class, 'cancel'])->whereUuid('emergency')->name('legacy.requests.cancel');
});
