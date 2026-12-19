<?php

use App\Http\Controllers\Inpatient\AdmissionController;
use App\Http\Controllers\Inpatient\WardController;
use Illuminate\Support\Facades\Route;

/*
| Phase 4: in-patients (docs/inpatient.md). Permissions are enforced here and
| again in AdmissionService; hiding a button is cosmetic. Another branch's
| admission is a 404 (branch scope).
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('ward', WardController::class)
        ->middleware(['can:ipd.view', 'audit.access:inpatient.ward.viewed'])->name('inpatient.ward');

    Route::prefix('admissions')->name('inpatient.admissions.')->group(function () {
        Route::get('create', [AdmissionController::class, 'create'])->middleware('can:ipd.admit')->name('create');
        Route::post('/', [AdmissionController::class, 'store'])->middleware(['can:ipd.admit', 'throttle:60,1'])->name('store');
        Route::get('{admission}', [AdmissionController::class, 'show'])->whereNumber('admission')
            ->middleware(['can:ipd.view', 'audit.access:inpatient.admission.viewed,admission'])->name('show');
        Route::post('{admission}/transfer', [AdmissionController::class, 'transfer'])->whereNumber('admission')
            ->middleware(['can:ipd.transfer', 'throttle:60,1'])->name('transfer');
        Route::post('{admission}/discharge', [AdmissionController::class, 'discharge'])->whereNumber('admission')
            ->middleware(['can:ipd.discharge', 'throttle:60,1'])->name('discharge');
    });
});
