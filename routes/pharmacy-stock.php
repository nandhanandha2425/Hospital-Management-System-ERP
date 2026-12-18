<?php

use App\Http\Controllers\Pharmacy\StockBatchController;
use App\Http\Controllers\Pharmacy\StockDashboardController;
use App\Http\Controllers\Pharmacy\StockExpiryController;
use App\Http\Controllers\Pharmacy\StockListController;
use App\Http\Controllers\Pharmacy\StockReceiveController;
use Illuminate\Support\Facades\Route;

/*
| Pharmacy stock. Every action is behind `can:` plus the MedicineBatchPolicy (branch scope,
| head-pharmacist rule) and StockService re-checks the permission. Viewing is audited.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboards/pharmacy', StockDashboardController::class)->middleware(['role:pharmacist', 'can:pharmacy.stock.view'])->name('dashboard.pharmacy');

    Route::prefix('pharmacy/stock')->name('pharmacy.stock.')->group(function () {
        Route::get('/', [StockListController::class, 'index'])->middleware(['can:pharmacy.stock.view', 'audit.access:pharmacy.stock.viewed'])->name('index');
        Route::get('expiry', [StockExpiryController::class, 'index'])->middleware(['can:pharmacy.stock.view', 'audit.access:pharmacy.stock.viewed'])->name('expiry');
        Route::get('medicines', [StockListController::class, 'search'])->middleware('can:pharmacy.stock.manage')->name('medicines');
        Route::get('receive', [StockReceiveController::class, 'create'])->middleware('can:pharmacy.stock.manage')->name('receive');
        Route::post('receive', [StockReceiveController::class, 'store'])->middleware('can:pharmacy.stock.manage')->name('receive.store');
        Route::get('batches/{batch}', [StockBatchController::class, 'show'])->whereNumber('batch')->middleware(['can:pharmacy.stock.view', 'audit.access:pharmacy.stock.viewed'])->name('batch');
        Route::post('batches/{batch}/adjust', [StockBatchController::class, 'adjust'])->whereNumber('batch')->middleware('can:pharmacy.stock.adjust')->name('adjust');
        Route::post('batches/{batch}/write-off', [StockBatchController::class, 'writeOff'])->whereNumber('batch')->middleware('can:pharmacy.stock.adjust')->name('write-off');
    });
});
