<?php

// Routes for the patients module. Owned by one workstream; included from routes/hms.php.
// Every action is protected with can:module.action; {patient} is branch-scoped (404 across branches).
// URLs carry record ids only, never names, mobiles or UHIDs.

use App\Http\Controllers\Patients\PatientController;
use App\Http\Controllers\Patients\PatientSearchController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->prefix('patients')->name('patients.')->group(function () {
    // Page, and JSON for `?q=` (pickers in other modules). POST keeps the query out of the URL.
    Route::get('search', [PatientSearchController::class, 'index'])->middleware('can:patients.view')->name('search');
    Route::post('search', [PatientSearchController::class, 'submit'])->middleware('can:patients.view')->name('search.submit');
    Route::post('check-duplicate', [PatientSearchController::class, 'checkDuplicate'])->middleware('can:patients.create')->name('check-duplicate');
    Route::post('select', [PatientController::class, 'select'])->middleware('can:patients.view')->name('select');

    Route::post('/', [PatientController::class, 'store'])->middleware('can:patients.create')->name('store');
    Route::get('{patient}', [PatientController::class, 'show'])->whereNumber('patient')
        ->middleware(['can:patients.view', 'audit.access:patient.viewed,patient'])->name('show');
    Route::put('{patient}', [PatientController::class, 'update'])->whereNumber('patient')->middleware('can:patients.edit')->name('update');
    Route::post('{patient}/merge', [PatientController::class, 'merge'])->whereNumber('patient')->middleware('can:patients.merge')->name('merge');
});
