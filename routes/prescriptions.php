<?php

use App\Http\Controllers\Prescriptions\PrescriptionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('encounters/{encounter}/prescriptions', [PrescriptionController::class, 'index'])->whereNumber('encounter')->middleware(['can:prescriptions.view', 'audit.access:prescription.viewed'])->name('prescriptions.for-encounter');
    Route::post('encounters/{encounter}/prescriptions', [PrescriptionController::class, 'store'])->whereNumber('encounter')->middleware('can:prescriptions.create')->name('prescriptions.store');
    Route::put('prescriptions/{prescription}', [PrescriptionController::class, 'update'])->whereNumber('prescription')->middleware('can:prescriptions.edit')->name('prescriptions.update');
    Route::post('prescriptions/{prescription}/sign', [PrescriptionController::class, 'sign'])->whereNumber('prescription')->middleware('can:prescriptions.edit')->name('prescriptions.sign');
    Route::post('prescriptions/{prescription}/cancel', [PrescriptionController::class, 'cancel'])->whereNumber('prescription')->middleware('can:prescriptions.cancel')->name('prescriptions.cancel');
    Route::get('prescriptions/{prescription}/print', [PrescriptionController::class, 'print'])->whereNumber('prescription')->middleware(['can:prescriptions.view', 'audit.access:prescription.viewed'])->name('prescriptions.print');
    Route::get('medicines/search', [PrescriptionController::class, 'search'])->middleware('can:prescriptions.view')->name('medicines.search');
});
