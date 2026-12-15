<?php

// Routes for the scheduling module. Owned by one workstream; included from routes/hms.php.
// Protect actions with can:module.action; controllers also run the policies (permission + branch).

use App\Http\Controllers\Scheduling\AppointmentController;
use App\Http\Controllers\Scheduling\DoctorController;
use App\Http\Controllers\Scheduling\DoctorScheduleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('doctors', [DoctorController::class, 'index'])->middleware('can:appointments.view')->name('doctors.index');

    Route::prefix('appointments')->name('appointments.')->group(function () {
        Route::get('/', [AppointmentController::class, 'index'])->middleware('can:appointments.view')->name('index');
        Route::get('create', [AppointmentController::class, 'create'])->middleware('can:appointments.create')->name('create');
        Route::get('slots', [AppointmentController::class, 'slots'])->middleware('can:appointments.view')->name('slots');
        Route::post('/', [AppointmentController::class, 'store'])->middleware('can:appointments.create')->name('store');

        Route::post('{appointment}/cancel', [AppointmentController::class, 'cancel'])
            ->whereNumber('appointment')->middleware('can:appointments.cancel')->name('cancel');
        Route::post('{appointment}/reschedule', [AppointmentController::class, 'reschedule'])
            ->whereNumber('appointment')->middleware('can:appointments.edit')->name('reschedule');
        Route::post('{appointment}/no-show', [AppointmentController::class, 'noShow'])
            ->whereNumber('appointment')->middleware('can:appointments.edit')->name('no-show');
    });

    Route::prefix('admin/doctor-schedules')->name('admin.doctor-schedules.')->middleware('can:users.manage')->group(function () {
        Route::get('/', [DoctorScheduleController::class, 'index'])->name('index');
        Route::post('/', [DoctorScheduleController::class, 'store'])->name('store');
        Route::put('{doctorSchedule}', [DoctorScheduleController::class, 'update'])->whereNumber('doctorSchedule')->name('update');
        Route::post('{doctorSchedule}/deactivate', [DoctorScheduleController::class, 'deactivate'])
            ->whereNumber('doctorSchedule')->name('deactivate');
    });
});
