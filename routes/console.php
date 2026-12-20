<?php

use App\Models\PatientLoginCode;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Audit trail (docs/audit-and-logging.md): verify the hash chain, then export yesterday (UTC) for off-site copy.
Schedule::command('audit:verify')->dailyAt('01:30');
Schedule::command('audit:export')->dailyAt('01:45');

// Scheduling: mark booked appointments no-show after slot end + grace (config hms.no_show_grace_minutes).
Schedule::command('appointments:mark-no-shows')->everyFifteenMinutes()->withoutOverlapping();

// Patient portal: delete one-time sign-in codes (hashed) older than a day.
Schedule::command('model:prune', ['--model' => [PatientLoginCode::class]])->daily();
