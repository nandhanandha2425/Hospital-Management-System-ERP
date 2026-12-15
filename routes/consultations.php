<?php

use App\Http\Controllers\Consultations\ConsultationController;
use App\Http\Controllers\Consultations\PastVisitsController;
use App\Http\Controllers\Vitals\VitalsController;
use App\Http\Controllers\Vitals\VitalsQueueController;
use Illuminate\Support\Facades\Route;

// Consultations and vitals (docs/consultations.md). Included from routes/hms.php.
// Permissions: `can:` middleware here; ownership and branch rules in the policies.

Route::middleware(['auth', 'verified'])->group(function () {
    // Vitals: reception and nurses record; the nurse queue lists today's waiting encounters.
    Route::get('vitals/queue', [VitalsQueueController::class, 'index'])
        ->middleware('can:vitals.view')->name('vitals.queue');
    Route::post('encounters/{encounter}/vitals', [VitalsController::class, 'store'])
        ->whereNumber('encounter')->middleware('can:vitals.create')->name('vitals.store');
    Route::put('vitals/{vital}', [VitalsController::class, 'update'])
        ->whereNumber('vital')->middleware('can:vitals.edit')->name('vitals.update');

    // Consultations: the encounter's own doctor writes; nurses may read.
    Route::post('opd/encounters/{encounter}/consultation/open', [ConsultationController::class, 'open'])
        ->whereNumber('encounter')->middleware('can:consultations.create')->name('consultations.open');
    Route::get('consultations/{consultation}', [ConsultationController::class, 'show'])
        ->whereNumber('consultation')->middleware(['can:consultations.view', 'audit.access:consultation.viewed'])->name('consultations.show');
    Route::put('consultations/{consultation}/draft', [ConsultationController::class, 'saveDraft'])
        ->whereNumber('consultation')->middleware(['can:consultations.edit', 'throttle:120,1'])->name('consultations.draft');
    Route::post('consultations/{consultation}/sign', [ConsultationController::class, 'sign'])
        ->whereNumber('consultation')->middleware('can:consultations.sign')->name('consultations.sign');
    Route::post('consultations/{consultation}/addenda', [ConsultationController::class, 'storeAddendum'])
        ->whereNumber('consultation')->middleware('can:consultations.edit')->name('consultations.addenda.store');

    // Read-only past visits for a patient; break-glass reason required for doctors who have not treated them.
    Route::post('patients/{patient}/past-visits', PastVisitsController::class)
        ->whereNumber('patient')->middleware(['can:consultations.view', 'throttle:30,1'])->name('consultations.past-visits');
});
