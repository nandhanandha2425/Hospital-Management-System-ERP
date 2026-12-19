<?php

use App\Http\Controllers\Reports\ReportController;
use Illuminate\Support\Facades\Route;

/*
| Phase 5: daily reports (docs/reports.md). `reports.view` is held by the admin only.
| The numbers are counts and totals, never patient details; each view is audited.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('reports', ReportController::class)
        ->middleware(['can:reports.view', 'audit.access:reports.viewed'])->name('reports.index');
});
