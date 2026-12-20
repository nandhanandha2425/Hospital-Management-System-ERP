<?php

use App\Http\Controllers\PatientPortal\BookingController;
use App\Http\Controllers\PatientPortal\DocumentController;
use App\Http\Controllers\PatientPortal\PortalController;
use App\Http\Controllers\PatientPortal\SignInController;
use App\Http\Controllers\Patients\OnlineSignupController;
use App\Providers\PatientPortalServiceProvider;
use App\Services\PatientPortal\Sms\FakeSmsSender;
use App\Services\PatientPortal\Sms\SmsSender;
use Illuminate\Support\Facades\Route;

/*
| Patient portal (/patient). Patients sign in with the `patient` guard: they never
| reach staff routes (those need the `web` guard) and staff never reach these.
| URLs carry record ids only; ownership is checked on the server for every page
| and document (another patient's record is a 404).
*/

Route::prefix('patient')->name('patient.')->group(function () {
    Route::get('help', [SignInController::class, 'help'])->name('help');

    Route::middleware('patient.guest')->group(function () {
        Route::get('sign-in', [SignInController::class, 'show'])->name('sign-in');
        Route::post('sign-in', [SignInController::class, 'sendCode'])->middleware('throttle:patient-sign-in')->name('sign-in.send');
        Route::get('sign-in/code', [SignInController::class, 'showVerify'])->name('verify');
        Route::post('sign-in/code', [SignInController::class, 'verify'])->middleware('throttle:patient-sign-in')->name('verify.check');
        Route::post('sign-in/code/resend', [SignInController::class, 'resend'])->middleware('throttle:patient-sign-in')->name('verify.resend');
        Route::get('sign-up', [SignInController::class, 'showSignUp'])->name('sign-up');
        Route::post('sign-up', [SignInController::class, 'signUp'])->middleware('throttle:patient-sign-in')->name('sign-up.store');
    });

    Route::middleware('patient.auth')->group(function () {
        Route::get('/', [PortalController::class, 'dashboard'])->name('dashboard');
        Route::get('appointments', [PortalController::class, 'appointments'])->name('appointments');
        Route::get('appointments/{appointment}', [PortalController::class, 'appointment'])->whereNumber('appointment')->name('appointments.show');
        Route::get('records', [PortalController::class, 'records'])->name('records');
        Route::get('bills', [PortalController::class, 'bills'])->name('bills');
        Route::get('profile', [PortalController::class, 'profile'])->name('profile');
        Route::post('sign-out', [SignInController::class, 'signOut'])->name('sign-out');

        Route::get('book', [BookingController::class, 'doctors'])->name('book');
        Route::get('book/doctors/{doctor}', [BookingController::class, 'times'])->whereNumber('doctor')->name('book.times');
        Route::get('book/doctors/{doctor}/review', [BookingController::class, 'review'])->whereNumber('doctor')->name('book.review');
        Route::post('book', [BookingController::class, 'store'])->middleware('throttle:patient-sign-in')->name('book.store');

        Route::get('records/prescriptions/{prescription}', [DocumentController::class, 'prescription'])->whereNumber('prescription')->name('documents.prescription');
        Route::get('records/lab-reports/{order}', [DocumentController::class, 'labReport'])->whereNumber('order')->name('documents.lab-report');
        Route::get('bills/invoices/{invoice}', [DocumentController::class, 'invoice'])->whereNumber('invoice')->name('documents.invoice');
        Route::get('bills/receipts/{payment}', [DocumentController::class, 'receipt'])->whereNumber('payment')->name('documents.receipt');
    });
});

// Reception: online sign-ups that need identity confirmation (staff, branch-scoped).
Route::middleware(['auth', 'verified', 'can:patients.portal.verify'])->prefix('reception/online-sign-ups')->name('patients.online-signups.')->group(function () {
    Route::get('/', [OnlineSignupController::class, 'index'])->name('index');
    Route::get('{link}', [OnlineSignupController::class, 'show'])->whereNumber('link')->name('show');
    Route::post('{link}/link', [OnlineSignupController::class, 'link'])->whereNumber('link')->name('link');
    Route::post('{link}/new-record', [OnlineSignupController::class, 'createRecord'])->whereNumber('link')->name('new-record');
    Route::post('{link}/reject', [OnlineSignupController::class, 'reject'])->whereNumber('link')->name('reject');
});

// Local testing only: the fake SMS outbox. Not registered at all in production.
if (! app()->environment('production')) {
    Route::get('dev/sms', function () {
        abort_unless(PatientPortalServiceProvider::showsFakeOutbox(), 404);
        $sender = app(SmsSender::class);

        return response()->view('dev.sms', ['messages' => $sender instanceof FakeSmsSender ? $sender->messages() : []])
            ->header('Cache-Control', 'no-store');
    })->name('dev.sms');
}
