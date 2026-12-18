<?php

use App\Http\Controllers\Pharmacy\DispensingController;
use App\Http\Controllers\Pharmacy\DispensingQueueController;
use App\Http\Controllers\Pharmacy\DispensingSlipController;
use Illuminate\Support\Facades\Route;

/*
| Dispensing (docs/dispensing.md). Every route needs `prescriptions.dispense`; the policy also checks
| `prescriptions.view` and the branch. Another branch's prescription or dispensing is a 404 (branch scope).
*/

Route::middleware(['auth', 'verified', 'can:prescriptions.dispense'])->prefix('pharmacy')->name('pharmacy.')->group(function () {
    Route::get('queue', [DispensingQueueController::class, 'index'])->name('queue');
    Route::get('prescriptions/{prescription}', [DispensingController::class, 'show'])->whereNumber('prescription')->middleware('audit.access:prescription.viewed')->name('prescriptions.show');
    Route::post('prescriptions/{prescription}/dispense', [DispensingController::class, 'store'])->whereNumber('prescription')->name('dispense');
    Route::post('prescription-items/{prescriptionItem}/map', [DispensingController::class, 'mapItem'])->whereNumber('prescriptionItem')->name('map-item');
    Route::get('dispensings/{dispensing}', [DispensingSlipController::class, 'show'])->whereNumber('dispensing')->middleware('audit.access:pharmacy.dispensing.viewed')->name('dispensings.show');
});
