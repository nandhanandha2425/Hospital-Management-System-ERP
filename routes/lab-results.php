<?php

use App\Http\Controllers\Lab\ResultApprovalController;
use App\Http\Controllers\Lab\ResultCoverageController;
use App\Http\Controllers\Lab\ResultEntryController;
use App\Http\Controllers\Lab\ResultReleaseController;
use App\Http\Controllers\Lab\ResultViewController;
use Illuminate\Support\Facades\Route;

// Lab results: entry, two-person approval, amendment, clinician access (docs/lab-results.md).
// Included from routes/hms.php. Permissions: `can:` middleware here; branch and
// entrant/approver rules in LabResultPolicy and (authoritatively) ResultService.

Route::middleware(['auth', 'verified'])->prefix('lab-results')->name('lab.results.')->group(function () {
    // Technician bench.
    Route::get('entry', [ResultEntryController::class, 'index'])
        ->middleware('can:lab.results.enter')->name('entry');
    Route::post('items/{item}/result', [ResultEntryController::class, 'store'])
        ->whereNumber('item')->middleware(['can:lab.results.enter', 'throttle:120,1'])->name('store');
    Route::post('items/{item}/amend', [ResultEntryController::class, 'amend'])
        ->whereNumber('item')->middleware(['can:lab.results.enter', 'throttle:60,1'])->name('amend');

    // Senior technician approval (never your own entry).
    Route::get('approvals', [ResultApprovalController::class, 'index'])
        ->middleware('can:lab.results.approve')->name('approval-queue');
    Route::post('{result}/approve', [ResultApprovalController::class, 'approve'])
        ->whereNumber('result')->middleware(['can:lab.results.approve', 'throttle:120,1'])->name('approve');
    Route::post('{result}/return', [ResultApprovalController::class, 'return'])
        ->whereNumber('result')->middleware(['can:lab.results.approve', 'throttle:60,1'])->name('return');

    // Temporary coverage is assigned independently of clinical result access.
    Route::middleware('can:lab.results.coverage.manage')->prefix('coverage')->name('coverage.')->group(function () {
        Route::get('/', [ResultCoverageController::class, 'index'])
            ->middleware('audit.access:lab.release_coverage.viewed')->name('index');
        Route::put('{order}', [ResultCoverageController::class, 'update'])->whereNumber('order')->name('update');
        Route::delete('{order}', [ResultCoverageController::class, 'destroy'])->whereNumber('order')->name('destroy');
    });

    // Treating and covering doctors can release after approval.
    Route::get('mine', [ResultReleaseController::class, 'index'])
        ->middleware(['can:lab.results.release', 'audit.access:lab.results.inbox.viewed'])->name('mine');
    Route::post('{result}/release', [ResultReleaseController::class, 'release'])
        ->whereNumber('result')->middleware(['can:lab.results.release', 'throttle:60,1'])->name('release');

    // Read side: doctors (approved only) and lab staff (all versions).
    Route::get('encounters/{encounter}', [ResultViewController::class, 'forEncounter'])
        ->whereNumber('encounter')->middleware('can:lab.results.view')->name('for-encounter');
    Route::get('items/{item}', [ResultViewController::class, 'show'])
        ->whereNumber('item')->middleware('can:lab.results.view')->name('show');
});
