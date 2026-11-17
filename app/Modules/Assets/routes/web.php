<?php

use App\Modules\Assets\Http\Controllers\AdvisorController;
use App\Modules\Assets\Http\Controllers\AssetController;
use App\Modules\Assets\Http\Controllers\CategoryController;
use App\Modules\Assets\Http\Controllers\DisposalController;
use App\Modules\Assets\Http\Controllers\MaintenanceController;
use App\Modules\Assets\Http\Controllers\ReportController;
use App\Modules\Assets\Http\Controllers\ValuationController;
use Illuminate\Support\Facades\Route;

Route::middleware('household')->prefix('assets')->name('assets.')->whereUuid(['asset', 'category'])->group(function () {
    Route::get('/', [AssetController::class, 'index'])->name('index');
    Route::get('/create', [AssetController::class, 'create'])->name('create');
    Route::post('/', [AssetController::class, 'store'])->name('store');
    Route::post('/register', [AssetController::class, 'register'])->name('register');
    Route::post('/depreciation/run', [AssetController::class, 'runDepreciation'])->middleware('throttle:10,1')->name('depreciation.run');

    // Laporan & ekspor
    Route::get('/reports/register', [ReportController::class, 'register'])->name('reports.register');
    Route::get('/reports/schedule', [ReportController::class, 'schedule'])->name('reports.schedule');
    Route::get('/reports/by-category', [ReportController::class, 'byCategory'])->name('reports.by-category');

    // Kategori
    Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::post('/categories/{category}/toggle', [CategoryController::class, 'toggle'])->name('categories.toggle');

    // Aset tunggal
    Route::get('/{asset}', [AssetController::class, 'show'])->name('show');
    Route::put('/{asset}', [AssetController::class, 'update'])->name('update');
    Route::put('/{asset}/owners', [AssetController::class, 'owners'])->name('owners');
    Route::post('/{asset}/revise', [AssetController::class, 'revise'])->name('revise');
    Route::get('/{asset}/schedule/export', [ReportController::class, 'assetSchedule'])->name('schedule.export');
    Route::post('/{asset}/valuations', [ValuationController::class, 'store'])->name('valuations.store');
    Route::post('/{asset}/maintenance', [MaintenanceController::class, 'store'])->name('maintenance.store');
    Route::get('/{asset}/price-advisor', [AdvisorController::class, 'show'])->name('advisor');
    Route::get('/{asset}/dispose', [DisposalController::class, 'create'])->name('dispose.create');
    Route::post('/{asset}/dispose', [DisposalController::class, 'store'])->name('dispose.store');
});
