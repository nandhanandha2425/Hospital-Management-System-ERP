<?php

use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Hms\HomeController;
use Illuminate\Support\Facades\Route;

/*
| HMS routes: role-aware home, role dashboards and admin user management.
| Actions are protected with `can:module.action` (Gates from config/permissions.php);
| dashboards with `role:<name>`. Deactivated users are logged out by EnsureUserIsActive.
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('home', [HomeController::class, 'redirect'])->name('home.redirect');
    Route::get('home/roles', [HomeController::class, 'roles'])->name('home.roles');

    Route::prefix('dashboards')->name('dashboard.')->group(function () {
        Route::get('reception', [HomeController::class, 'reception'])->middleware('role:receptionist')->name('reception');
        Route::get('doctor', [HomeController::class, 'doctor'])->middleware('role:doctor')->name('doctor');
        Route::get('nurse', [HomeController::class, 'nurse'])->middleware('role:nurse')->name('nurse');
        Route::get('admin', [HomeController::class, 'admin'])->middleware('role:admin')->name('admin');
    });

    Route::prefix('admin/users')->name('admin.users.')->middleware('can:users.manage')->group(function () {
        Route::get('/', [UserController::class, 'index'])->name('index');
        Route::get('create', [UserController::class, 'create'])->name('create');
        Route::post('/', [UserController::class, 'store'])->name('store');
        Route::get('{user}/edit', [UserController::class, 'edit'])->whereNumber('user')->name('edit');
        Route::put('{user}', [UserController::class, 'update'])->whereNumber('user')->name('update');
        Route::post('{user}/two-factor/reset', [UserController::class, 'resetTwoFactor'])->whereNumber('user')->name('two-factor.reset');
        Route::post('{user}/deactivate', [UserController::class, 'deactivate'])->whereNumber('user')->name('deactivate');
        Route::post('{user}/reactivate', [UserController::class, 'reactivate'])->whereNumber('user')->name('reactivate');
    });
});

// Phase 1 module route files (each is owned by a single workstream).
foreach (['patients', 'scheduling', 'opd', 'consultations', 'prescriptions', 'lab', 'lab-results', 'pharmacy-stock', 'dispensing', 'refunds', 'billing', 'inpatient', 'reports'] as $module) {
    require __DIR__."/{$module}.php";
}
