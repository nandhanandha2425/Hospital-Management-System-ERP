<?php

use App\Http\Controllers\Reports\ReportController;
use Illuminate\Support\Facades\Route;

/*
| Phase 5: daily reports (docs/reports.md). The route needs `reports.payments.view` (admin and billing);
| the controller sends the OPD, admissions and occupancy tables only to `reports.view` (admin).
| The numbers are counts and totals, never patient details; each view is audited.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('reports', ReportController::class)
        ->middleware(['can:reports.payments.view', 'audit.access:reports.viewed'])->name('reports.index');
});
