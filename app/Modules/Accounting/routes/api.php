<?php

use App\Modules\Accounting\Http\Controllers\Api\AccountController;
use App\Modules\Accounting\Http\Controllers\Api\ReportController;
use App\Modules\Accounting\Http\Controllers\Api\TransactionController;
use Illuminate\Support\Facades\Route;

// /api/v1/finance/... : token Sanctum + rumah tangga aktif lewat header X-Household-Id.
Route::middleware('household.api')->prefix('finance')->name('api.finance.')->whereUuid(['account'])->group(function () {
    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::get('/accounts/{account}', [AccountController::class, 'show'])->name('accounts.show');

    Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::post('/transactions', [TransactionController::class, 'store'])->name('transactions.store');
    Route::get('/transactions/{transaction}', [TransactionController::class, 'show'])->whereUuid('transaction')->name('transactions.show');
    Route::put('/transactions/{transaction}', [TransactionController::class, 'update'])->whereUuid('transaction')->name('transactions.update');
    Route::delete('/transactions/{transaction}', [TransactionController::class, 'destroy'])->whereUuid('transaction')->name('transactions.destroy');
    Route::post('/transactions/{transaction}/submit', [TransactionController::class, 'submit'])->whereUuid('transaction')->name('transactions.submit');
    Route::post('/transactions/{transaction}/approve', [TransactionController::class, 'approve'])->whereUuid('transaction')->name('transactions.approve');
    Route::post('/transactions/{transaction}/post', [TransactionController::class, 'post'])->whereUuid('transaction')->name('transactions.post');
    Route::post('/transactions/{transaction}/void', [TransactionController::class, 'void'])->whereUuid('transaction')->name('transactions.void');

    Route::get('/reports/dashboard', [ReportController::class, 'dashboard'])->name('reports.dashboard');
    Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet'])->name('reports.balance-sheet');
    Route::get('/reports/income-statement', [ReportController::class, 'incomeStatement'])->name('reports.income-statement');
    Route::get('/reports/cash-flow', [ReportController::class, 'cashFlow'])->name('reports.cash-flow');
    Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial-balance');
});
