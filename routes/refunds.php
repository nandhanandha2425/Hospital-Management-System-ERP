<?php

use App\Http\Controllers\Billing\OutstandingController;
use App\Http\Controllers\Billing\RefundController;
use Illuminate\Support\Facades\Route;

// Refunds (two-person approval) and outstanding balances (docs/refunds.md).
// Included from routes/hms.php. Permissions: `can:` middleware here; branch and
// requester/approver rules in RefundPolicy and (authoritatively) RefundService.

Route::middleware(['auth', 'verified'])->prefix('billing')->name('billing.')->group(function () {
    Route::get('refunds', [RefundController::class, 'index'])
        ->middleware(['can:viewAny,App\Models\Refund', 'audit.access:billing.refund.viewed'])->name('refunds.index');
    Route::get('refunds/pending', [RefundController::class, 'pending'])
        ->middleware('can:billing.refunds.approve')->name('refunds.pending');
    Route::get('invoices/{invoice}/refunds', [RefundController::class, 'forInvoice'])
        ->whereNumber('invoice')
        ->middleware(['can:viewForInvoice,App\Models\Refund,invoice', 'audit.access:billing.refund.viewed,invoice'])->name('refunds.for-invoice');

    // Billing staff request; the requester is always the signed-in user.
    Route::post('payments/{payment}/refunds', [RefundController::class, 'store'])
        ->whereNumber('payment')->middleware(['can:billing.refunds.request', 'throttle:60,1'])->name('refunds.store');

    // A different user with billing.refunds.approve decides (never the requester).
    Route::post('refunds/{refund}/approve', [RefundController::class, 'approve'])
        ->whereNumber('refund')->middleware(['can:billing.refunds.approve', 'throttle:60,1'])->name('refunds.approve');
    Route::post('refunds/{refund}/reject', [RefundController::class, 'reject'])
        ->whereNumber('refund')->middleware(['can:billing.refunds.approve', 'throttle:60,1'])->name('refunds.reject');

    Route::get('outstanding', OutstandingController::class)
        ->middleware(['can:billing.invoices.view', 'audit.access:billing.outstanding.viewed'])->name('outstanding');
});
