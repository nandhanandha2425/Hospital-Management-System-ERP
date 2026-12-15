<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

beforeEach(function () {
    $this->doctor = F::doctor();
    $this->patient = F::patient();
});

function appointmentAt(string $startUtc, array $attributes = []): Appointment
{
    $start = CarbonImmutable::parse($startUtc, 'UTC');

    return Appointment::factory()->create($attributes + [
        'patient_id' => test()->patient->id,
        'doctor_id' => test()->doctor->id,
        'slot_start' => $start,
        'slot_end' => $start->addMinutes(15),
    ]);
}

it('marks only booked appointments past slot end + grace, and clears their slot_lock', function () {
    $due = appointmentAt('2026-12-16 03:30:00'); // ends 03:45Z, grace until 04:15Z
    $inGrace = appointmentAt('2026-12-16 03:45:00'); // ends 04:00Z
    $future = appointmentAt('2026-12-16 05:00:00');
    $checkedIn = appointmentAt('2026-12-16 03:00:00', ['status' => AppointmentStatus::CheckedIn]);
    $cancelled = appointmentAt('2026-12-16 02:45:00', ['status' => AppointmentStatus::Cancelled]);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 04:15:00', 'UTC'));
    $this->artisan('appointments:mark-no-shows')->expectsOutputToContain('Marked 1')->assertSuccessful();

    expect($due->fresh()->status)->toBe(AppointmentStatus::NoShow)
        ->and($due->fresh()->slot_lock)->toBeNull()
        ->and($inGrace->fresh()->status)->toBe(AppointmentStatus::Booked)
        ->and($future->fresh()->status)->toBe(AppointmentStatus::Booked)
        ->and($checkedIn->fresh()->status)->toBe(AppointmentStatus::CheckedIn)
        ->and($checkedIn->fresh()->slot_lock)->not->toBeNull()
        ->and($cancelled->fresh()->status)->toBe(AppointmentStatus::Cancelled);

    $entry = AuditLog::query()->where('action', 'appointment.no_show')->sole();
    expect($entry->user_id)->toBeNull()
        ->and($entry->metadata['automatic'])->toBeTrue()
        ->and($entry->metadata['branch_id'])->toBe($due->branch_id)
        ->and(json_encode($entry->getAttributes()))->not->toContain($this->patient->name);
});

it('is idempotent and handles every branch', function () {
    $other = F::branch('BR2');
    $a = appointmentAt('2026-12-16 03:00:00');
    $b = appointmentAt('2026-12-16 03:00:00', [
        'branch_id' => $other->id,
        'patient_id' => F::patient($other)->id,
        'doctor_id' => F::doctor($other)->id,
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));
    $this->artisan('appointments:mark-no-shows')->expectsOutputToContain('Marked 2');
    $this->artisan('appointments:mark-no-shows')->expectsOutputToContain('Marked 0');

    expect($a->fresh()->status)->toBe(AppointmentStatus::NoShow)
        ->and($b->fresh()->status)->toBe(AppointmentStatus::NoShow);
});

it('honours a configured grace period', function () {
    config(['hms.no_show_grace_minutes' => 120]);
    $appointment = appointmentAt('2026-12-16 03:00:00'); // ends 03:15Z

    $this->travelTo(CarbonImmutable::parse('2026-12-16 05:00:00', 'UTC'));
    $this->artisan('appointments:mark-no-shows');
    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Booked);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 05:15:00', 'UTC'));
    $this->artisan('appointments:mark-no-shows');
    expect($appointment->fresh()->status)->toBe(AppointmentStatus::NoShow);
});

it('is scheduled every 15 minutes', function () {
    $events = collect(app(Schedule::class)->events())
        ->mapWithKeys(fn ($event) => [trim(str($event->command)->after('artisan')->replace(["'", '"'], '')) => $event->expression]);

    expect($events->get('appointments:mark-no-shows'))->toBe('*/15 * * * *');
});
