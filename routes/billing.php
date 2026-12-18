<?php

use App\Http\Controllers\Billing\InvoiceController;
use App\Http\Controllers\Billing\InvoiceDashboardController;
use App\Http\Controllers\Billing\InvoiceLineController;
use App\Http\Controllers\Billing\PaymentController;
use App\Http\Controllers\Billing\PriceController;
use App\Http\Controllers\Billing\ReceiptController;
use Illuminate\Support\Facades\Route;

/*
| Billing core (docs/billing.md). Included from routes/hms.php. Every action is behind
| `can:`; InvoicePolicy/PaymentPolicy add the branch; the services re-check state on
| locked rows. Invoice and receipt views are audited. Refunds live in routes/refunds.php.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboards/billing', InvoiceDashboardController::class)->middleware(['role:billing', 'can:billing.invoices.view'])->name('dashboard.billing');

    Route::prefix('billing')->name('billing.')->group(function () {
        Route::get('invoices', [InvoiceController::class, 'index'])->middleware('can:billing.invoices.view')->name('invoices.index');
        Route::get('invoices/new', [InvoiceController::class, 'createForEncounter'])->middleware('can:billing.invoices.create')->name('invoices.create-for-encounter');
        Route::post('invoices', [InvoiceController::class, 'store'])->middleware(['can:billing.invoices.create', 'throttle:60,1'])->name('invoices.store');

        Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice')
            ->middleware(['can:billing.invoices.view', 'audit.access:billing.invoice.viewed'])->name('invoices.show');
        Route::get('invoices/{invoice}/print', [InvoiceController::class, 'print'])->whereNumber('invoice')
            ->middleware(['can:billing.invoices.view', 'audit.access:billing.invoice.viewed'])->name('invoices.print');
        Route::get('invoices/{invoice}/edit', [InvoiceController::class, 'edit'])->whereNumber('invoice')
            ->middleware(['can:billing.invoices.view', 'audit.access:billing.invoice.viewed'])->name('invoices.edit');

        Route::middleware(['can:billing.invoices.edit', 'throttle:120,1'])->group(function () {
            Route::put('invoices/{invoice}', [InvoiceController::class, 'update'])->whereNumber('invoice')->name('invoices.update');
            Route::put('invoices/{invoice}/discount', [InvoiceController::class, 'discount'])->whereNumber('invoice')->name('invoices.discount');
            Route::post('invoices/{invoice}/lines', [InvoiceLineController::class, 'store'])->whereNumber('invoice')->name('invoices.lines.store');
            Route::delete('invoices/{invoice}/lines/{item}', [InvoiceLineController::class, 'destroy'])->whereNumber(['invoice', 'item'])->name('invoices.lines.destroy');
            Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue'])->whereNumber('invoice')->name('invoices.issue');
            Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->whereNumber('invoice')->name('invoices.cancel');
            Route::post('encounters/{encounter}/fee-waiver', [InvoiceController::class, 'waiveFee'])->whereNumber('encounter')->name('fee.waive');
        });

        Route::post('invoices/{invoice}/payments', [PaymentController::class, 'store'])->whereNumber('invoice')
            ->middleware(['can:billing.payments.create', 'throttle:60,1'])->name('payments.store');
        Route::get('receipts/{payment}', [ReceiptController::class, 'show'])->whereNumber('payment')
            ->middleware(['can:billing.invoices.view', 'audit.access:billing.receipt.viewed'])->name('receipts.show');

        Route::get('prices', [PriceController::class, 'index'])->middleware('can:billing.prices.manage')->name('prices.index');
        Route::put('prices', [PriceController::class, 'update'])->middleware(['can:billing.prices.manage', 'throttle:120,1'])->name('prices.update');
    });
});
