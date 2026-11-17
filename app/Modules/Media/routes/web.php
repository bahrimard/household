<?php

use App\Modules\Media\Http\Controllers\ActivityController;
use App\Modules\Media\Http\Controllers\AlbumController;
use App\Modules\Media\Http\Controllers\GalleryController;
use App\Modules\Media\Http\Controllers\MediaFileController;
use App\Modules\Media\Http\Controllers\StorageController;
use Illuminate\Support\Facades\Route;

Route::middleware('household')->group(function () {
    // Galeri. Rute statis didaftarkan sebelum {asset}.
    Route::get('/gallery', [GalleryController::class, 'index'])->name('gallery.index');
    Route::post('/gallery', [GalleryController::class, 'upload'])->middleware('throttle:120,1')->name('gallery.upload');

    Route::get('/gallery/albums', [AlbumController::class, 'index'])->name('gallery.albums');
    Route::post('/gallery/albums', [AlbumController::class, 'store'])->name('gallery.albums.store');
    Route::get('/gallery/albums/{album}', [AlbumController::class, 'show'])->whereUuid('album')->name('gallery.albums.show');
    Route::post('/gallery/albums/{album}/items', [AlbumController::class, 'addItem'])->whereUuid('album')->name('gallery.albums.items.store');
    Route::delete('/gallery/albums/{album}/items/{asset}', [AlbumController::class, 'removeItem'])->whereUuid(['album', 'asset'])->name('gallery.albums.items.destroy');
    Route::delete('/gallery/albums/{album}', [AlbumController::class, 'destroy'])->whereUuid('album')->name('gallery.albums.destroy');

    Route::get('/gallery/storage', [StorageController::class, 'index'])->name('gallery.storage');
    Route::post('/gallery/storage', [StorageController::class, 'store'])->name('gallery.storage.store');
    Route::post('/gallery/storage/{provider}/default', [StorageController::class, 'makeDefault'])->whereUuid('provider')->name('gallery.storage.default');
    Route::delete('/gallery/storage/{provider}', [StorageController::class, 'destroy'])->whereUuid('provider')->name('gallery.storage.destroy');

    Route::post('/gallery/uploads/{job}/retry', [GalleryController::class, 'retryJob'])->whereUuid('job')->name('gallery.uploads.retry');

    Route::get('/gallery/{asset}', [GalleryController::class, 'show'])->whereUuid('asset')->name('gallery.show');
    Route::put('/gallery/{asset}', [GalleryController::class, 'update'])->whereUuid('asset')->name('gallery.update');
    Route::delete('/gallery/{asset}', [GalleryController::class, 'destroy'])->whereUuid('asset')->name('gallery.destroy');
    Route::post('/gallery/{asset}/share', [GalleryController::class, 'share'])->whereUuid('asset')->name('gallery.share');
    Route::delete('/gallery/{asset}/share/{share}', [GalleryController::class, 'unshare'])->whereUuid(['asset', 'share'])->name('gallery.unshare');
    Route::put('/gallery/{asset}/activity', [GalleryController::class, 'setActivity'])->whereUuid('asset')->name('gallery.activity');
    Route::post('/gallery/{asset}/youtube', [GalleryController::class, 'youtube'])->whereUuid('asset')->name('gallery.youtube');

    // Isi berkas: satu-satunya jalur (otorisasi + file_access_logs). Tidak ada URL publik.
    Route::get('/gallery/{asset}/file', [MediaFileController::class, 'view'])->whereUuid('asset')->name('gallery.file');
    Route::get('/gallery/{asset}/download', [MediaFileController::class, 'download'])->whereUuid('asset')->name('gallery.download');
    Route::get('/gallery/{asset}/thumb', [MediaFileController::class, 'thumb'])->whereUuid('asset')->name('gallery.thumb');

    // Aktivitas
    Route::get('/activities', [ActivityController::class, 'index'])->name('activities.index');
    Route::get('/activities/create', [ActivityController::class, 'create'])->name('activities.create');
    Route::post('/activities', [ActivityController::class, 'store'])->name('activities.store');
    Route::get('/activities/{activity}', [ActivityController::class, 'show'])->whereUuid('activity')->name('activities.show');
    Route::get('/activities/{activity}/edit', [ActivityController::class, 'edit'])->whereUuid('activity')->name('activities.edit');
    Route::put('/activities/{activity}', [ActivityController::class, 'update'])->whereUuid('activity')->name('activities.update');
    Route::delete('/activities/{activity}', [ActivityController::class, 'destroy'])->whereUuid('activity')->name('activities.destroy');
    Route::get('/activities/{activity}/report', [ActivityController::class, 'report'])->whereUuid('activity')->name('activities.report');
    Route::get('/activities/{activity}/report.pdf', [ActivityController::class, 'reportPdf'])->whereUuid('activity')->name('activities.report.pdf');
    Route::post('/activities/{activity}/media', [ActivityController::class, 'attachMedia'])->whereUuid('activity')->name('activities.media.store');
    Route::delete('/activities/{activity}/media/{asset}', [ActivityController::class, 'detachMedia'])->whereUuid(['activity', 'asset'])->name('activities.media.destroy');
    Route::post('/activities/{activity}/places', [ActivityController::class, 'storePlace'])->whereUuid('activity')->name('activities.places.store');
    Route::delete('/activities/{activity}/places/{place}', [ActivityController::class, 'destroyPlace'])->whereUuid(['activity', 'place'])->name('activities.places.destroy');
    Route::put('/activities/{activity}/event', [ActivityController::class, 'linkEvent'])->whereUuid('activity')->name('activities.event');
    Route::post('/activities/{activity}/live', [ActivityController::class, 'startLive'])->whereUuid('activity')->name('activities.live.start');
    Route::post('/activities/{activity}/live/{link}/end', [ActivityController::class, 'endLive'])->whereUuid(['activity', 'link'])->name('activities.live.end');
});
