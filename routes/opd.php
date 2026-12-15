<?php

// Routes for the opd module (check-in and doctor queues). Included from routes/hms.php.
// Every route is can:-guarded; controllers add policy + branch checks. See docs/opd-queue.md.

use App\Http\Controllers\Opd\CheckInController;
use App\Http\Controllers\Opd\EncounterQueueController;
use App\Http\Controllers\Opd\QueueController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('appointments/{appointment}/check-in', [CheckInController::class, 'store'])
        ->whereNumber('appointment')->middleware('can:appointments.checkin')->name('opd.checkin');

    Route::prefix('opd')->name('opd.')->group(function () {
        Route::get('walk-in', [CheckInController::class, 'createWalkIn'])
            ->middleware('can:appointments.checkin')->name('walk-ins.create');
        Route::post('walk-ins', [CheckInController::class, 'walkIn'])
            ->middleware('can:appointments.checkin')->name('walk-ins.store');

        Route::get('desk', [QueueController::class, 'desk'])->middleware('can:queue.view')->name('desk');
        Route::post('desk/doctor', [QueueController::class, 'selectDoctor'])->middleware('can:queue.view')->name('desk.select-doctor');

        Route::get('queue', [QueueController::class, 'doctorQueue'])->middleware('can:queue.view')->name('queue');
        Route::get('queue.json', [QueueController::class, 'poll'])->middleware('can:queue.view')->name('queue.poll');

        Route::prefix('encounters/{encounter}')->whereNumber('encounter')->name('encounters.')->group(function () {
            Route::post('call-in', [EncounterQueueController::class, 'callIn'])->middleware('can:consultations.create')->name('call-in');
            Route::post('reorder', [EncounterQueueController::class, 'reorder'])->middleware('can:queue.manage')->name('reorder');
            Route::post('cancel', [EncounterQueueController::class, 'cancel'])->middleware('can:queue.manage')->name('cancel');
        });
    });
});
