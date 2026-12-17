<?php

use App\Http\Controllers\Lab\LabOrderController;
use App\Http\Controllers\Lab\LabWorklistController;
use App\Http\Controllers\Lab\SampleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboards/lab', [LabWorklistController::class, 'dashboard'])->middleware(['role:lab_technician', 'can:lab.orders.view'])->name('dashboard.lab');
    Route::get('lab/worklist', [LabWorklistController::class, 'index'])->middleware(['can:lab.orders.view', 'role:nurse,lab_technician', 'audit.access:lab.worklist.viewed'])->name('lab.worklist');
    Route::get('encounters/{encounter}/lab/orders', [LabOrderController::class, 'index'])->whereNumber('encounter')->middleware(['can:lab.orders.view', 'audit.access:lab.order.viewed'])->name('lab.orders.for-encounter');
    Route::post('encounters/{encounter}/lab/orders', [LabOrderController::class, 'store'])->whereNumber('encounter')->middleware('can:lab.orders.create')->name('lab.orders.store');
    Route::get('encounters/{encounter}/lab/tests', [LabOrderController::class, 'search'])->whereNumber('encounter')->middleware('can:lab.orders.create')->name('lab.tests.search');
    Route::post('lab/items/{item}/cancel', [LabOrderController::class, 'cancel'])->whereNumber('item')->middleware('can:lab.orders.cancel')->name('lab.items.cancel');
    Route::post('lab/items/{item}/collect', [SampleController::class, 'collect'])->whereNumber('item')->middleware('can:lab.samples.collect')->name('lab.items.collect');
    Route::post('lab/items/{item}/receive', [SampleController::class, 'receive'])->whereNumber('item')->middleware('can:lab.samples.receive')->name('lab.items.receive');
    Route::post('lab/items/{item}/reject', [SampleController::class, 'reject'])->whereNumber('item')->middleware('can:lab.samples.receive')->name('lab.items.reject');
});
