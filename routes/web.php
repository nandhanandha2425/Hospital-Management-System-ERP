<?php

use App\Services\Rbac\HomeRedirector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome');
})->name('home');

// "Dashboard" links (the welcome page, the error pages, password confirmation) land here. Send the user to
// their own role's dashboard instead of the empty starter page. Only a user with no role home sees the page.
Route::get('dashboard', function (Request $request, HomeRedirector $home) {
    $target = $home->pathFor($request->user());

    return $target === route('dashboard', absolute: false)
        ? Inertia::render('Dashboard')
        : redirect($target);
})->middleware(['auth', 'verified'])->name('dashboard');

require __DIR__.'/hms.php';
require __DIR__.'/patient-portal.php';
require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
