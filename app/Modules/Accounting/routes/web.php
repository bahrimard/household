<?php

use App\Modules\Accounting\Http\Controllers\AccountController;
use App\Modules\Accounting\Http\Controllers\BudgetController;
use App\Modules\Accounting\Http\Controllers\CounterpartyController;
use App\Modules\Accounting\Http\Controllers\ImportController;
use App\Modules\Accounting\Http\Controllers\OpeningBalanceController;
use App\Modules\Accounting\Http\Controllers\PeriodController;
use App\Modules\Accounting\Http\Controllers\ReconciliationController;
use App\Modules\Accounting\Http\Controllers\RecurringController;
use App\Modules\Accounting\Http\Controllers\ReportController;
use App\Modules\Accounting\Http\Controllers\TransactionController;
use Illuminate\Support\Facades\Route;

Route::middleware('household')->prefix('finance')->name('finance.')
    ->whereUuid(['transaction', 'attachment', 'account', 'period', 'batch', 'reconciliation', 'budget', 'recurring', 'counterparty'])
    ->group(function () {
        Route::get('/', [ReportController::class, 'dashboard'])->name('index');

        // Transaksi (formulir sederhana/lanjutan, siklus, lampiran)
        Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
        Route::get('/transactions/create', [TransactionController::class, 'create'])->name('transactions.create');
        Route::post('/transactions', [TransactionController::class, 'store'])->name('transactions.store');
        Route::get('/transactions/{transaction}', [TransactionController::class, 'show'])->name('transactions.show');
        Route::get('/transactions/{transaction}/edit', [TransactionController::class, 'edit'])->name('transactions.edit');
        Route::put('/transactions/{transaction}', [TransactionController::class, 'update'])->name('transactions.update');
        Route::delete('/transactions/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');
        Route::post('/transactions/{transaction}/submit', [TransactionController::class, 'submit'])->name('transactions.submit');
        Route::post('/transactions/{transaction}/return', [TransactionController::class, 'returnToDraft'])->name('transactions.return');
        Route::post('/transactions/{transaction}/approve', [TransactionController::class, 'approve'])->name('transactions.approve');
        Route::post('/transactions/{transaction}/post', [TransactionController::class, 'post'])->name('transactions.post');
        Route::post('/transactions/{transaction}/void', [TransactionController::class, 'void'])->name('transactions.void');
        Route::post('/transactions/{transaction}/attachments', [TransactionController::class, 'storeAttachment'])->middleware('throttle:30,1')->name('transactions.attachments.store');
        Route::get('/transactions/{transaction}/attachments/{attachment}', [TransactionController::class, 'downloadAttachment'])->name('transactions.attachments.download');
        Route::delete('/transactions/{transaction}/attachments/{attachment}', [TransactionController::class, 'destroyAttachment'])->name('transactions.attachments.destroy');

        // Bagan akun
        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::get('/accounts/export', [AccountController::class, 'export'])->name('accounts.export');
        Route::post('/accounts/import', [AccountController::class, 'import'])->middleware('throttle:10,1')->name('accounts.import');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::get('/accounts/{account}', [AccountController::class, 'show'])->name('accounts.show');
        Route::put('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::post('/accounts/{account}/toggle', [AccountController::class, 'toggle'])->name('accounts.toggle');
        Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');

        // Laporan
        Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet'])->name('reports.balance-sheet');
        Route::get('/reports/income-statement', [ReportController::class, 'incomeStatement'])->name('reports.income-statement');
        Route::get('/reports/cash-flow', [ReportController::class, 'cashFlow'])->name('reports.cash-flow');
        Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial-balance');
        Route::get('/reports/journal', [ReportController::class, 'journal'])->name('reports.journal');
        Route::get('/reports/ledger/{account}', [ReportController::class, 'ledger'])->name('reports.ledger');

        // Periode, saldo awal, lawan transaksi
        Route::get('/periods', [PeriodController::class, 'index'])->name('periods.index');
        Route::post('/periods', [PeriodController::class, 'store'])->name('periods.store');
        Route::post('/periods/{period}/close', [PeriodController::class, 'close'])->name('periods.close');
        Route::post('/periods/{period}/reopen', [PeriodController::class, 'reopen'])->name('periods.reopen');
        Route::post('/periods/{period}/lock', [PeriodController::class, 'lock'])->name('periods.lock');
        Route::get('/opening-balance', [OpeningBalanceController::class, 'show'])->name('opening-balance.show');
        Route::post('/opening-balance', [OpeningBalanceController::class, 'store'])->name('opening-balance.store');
        Route::get('/counterparties', [CounterpartyController::class, 'index'])->name('counterparties.index');
        Route::post('/counterparties', [CounterpartyController::class, 'store'])->name('counterparties.store');
        Route::post('/counterparties/{counterparty}/toggle', [CounterpartyController::class, 'toggle'])->name('counterparties.toggle');

        // Impor
        Route::get('/import', [ImportController::class, 'index'])->name('import.index');
        Route::post('/import', [ImportController::class, 'upload'])->middleware('throttle:20,1')->name('import.upload');
        Route::get('/import/{batch}', [ImportController::class, 'show'])->name('import.show');
        Route::post('/import/{batch}/map', [ImportController::class, 'map'])->name('import.map');
        Route::post('/import/{batch}/commit', [ImportController::class, 'commit'])->name('import.commit');
        Route::post('/import/{batch}/rollback', [ImportController::class, 'rollback'])->name('import.rollback');
        Route::delete('/import/{batch}', [ImportController::class, 'discard'])->name('import.discard');
        Route::get('/import/{batch}/errors', [ImportController::class, 'errors'])->name('import.errors');

        // Rekonsiliasi, anggaran, transaksi berulang
        Route::get('/reconciliations', [ReconciliationController::class, 'index'])->name('reconciliations.index');
        Route::post('/reconciliations', [ReconciliationController::class, 'store'])->name('reconciliations.store');
        Route::get('/reconciliations/{reconciliation}', [ReconciliationController::class, 'show'])->name('reconciliations.show');
        Route::post('/reconciliations/{reconciliation}/toggle', [ReconciliationController::class, 'toggle'])->name('reconciliations.toggle');
        Route::post('/reconciliations/{reconciliation}/complete', [ReconciliationController::class, 'complete'])->name('reconciliations.complete');
        Route::delete('/reconciliations/{reconciliation}', [ReconciliationController::class, 'cancel'])->name('reconciliations.cancel');
        Route::get('/budgets', [BudgetController::class, 'index'])->name('budgets.index');
        Route::post('/budgets', [BudgetController::class, 'store'])->name('budgets.store');
        Route::delete('/budgets/{budget}', [BudgetController::class, 'destroy'])->name('budgets.destroy');
        Route::get('/recurring', [RecurringController::class, 'index'])->name('recurring.index');
        Route::post('/recurring', [RecurringController::class, 'store'])->name('recurring.store');
        Route::post('/recurring/{recurring}/toggle', [RecurringController::class, 'toggle'])->name('recurring.toggle');
        Route::delete('/recurring/{recurring}', [RecurringController::class, 'destroy'])->name('recurring.destroy');
    });
