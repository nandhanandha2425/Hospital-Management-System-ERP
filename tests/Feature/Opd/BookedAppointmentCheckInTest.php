<?php

use App\Enums\AppointmentStatus;
use App\Models\Encounter;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Opd\OpdFixtures;

uses(OpdFixtures::class);

beforeEach(function () {
    $this->setUpOpd(); // "now" is 10:00 IST; check-in opens 60 minutes before the slot
    $this->withoutVite();
});

it('offers the patient\'s booked appointment on the walk-in page', function () {
    $appointment = $this->appointmentAt('10:15');

    $this->actingAs($this->reception)->get(route('opd.walk-ins.create', ['patient_id' => $appointment->patient_id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('hms/reception/WalkIn')
            ->has('booked_appointments', 1)
            ->where('booked_appointments.0.id', (string) $appointment->id)
            ->where('booked_appointments.0.doctor_id', (string) $this->doctor->id)
            ->where('booked_appointments.0.check_in_url', "/appointments/{$appointment->id}/check-in"));
});

it('leaves out other patients, other days and appointments that are already checked in', function () {
    $mine = $this->appointmentAt('10:15');
    $this->appointmentAt('10:30'); // somebody else's
    $this->appointmentAt('10:45', ['patient_id' => $mine->patient_id], '2026-12-16'); // tomorrow
    $this->appointmentAt('11:00', ['patient_id' => $mine->patient_id, 'status' => 'checked_in']);
    $this->appointmentAt('11:15', ['patient_id' => $mine->patient_id, 'status' => 'cancelled']);

    $this->actingAs($this->reception)->get(route('opd.walk-ins.create', ['patient_id' => $mine->patient_id]))
        ->assertInertia(fn (Assert $page) => $page->has('booked_appointments', 1)->where('booked_appointments.0.id', (string) $mine->id));

    $this->actingAs($this->reception)->get(route('opd.walk-ins.create'))
        ->assertInertia(fn (Assert $page) => $page->where('booked_appointments', []));
});

it('moves the booked appointment into the queue with one token, however many times it is clicked', function () {
    $appointment = $this->appointmentAt('10:15');

    foreach (range(1, 3) as $click) {
        $this->actingAs($this->reception)->from('/opd/walk-in')
            ->post(route('opd.checkin', $appointment), ['return' => 'desk'])
            ->assertRedirect(route('opd.desk'))
            ->assertSessionHas('success', 'Checked in. Token T-01.');
    }

    expect(Encounter::query()->count())->toBe(1)
        ->and(Encounter::query()->sole()->token_no)->toBe(1)
        ->and($appointment->fresh()->status)->toBe(AppointmentStatus::CheckedIn);

    // It no longer shows as a booked appointment on the walk-in page.
    $this->actingAs($this->reception)->get(route('opd.walk-ins.create', ['patient_id' => $appointment->patient_id]))
        ->assertInertia(fn (Assert $page) => $page->where('booked_appointments', []));
});

it('refuses the booked check-in before its window opens, and a walk-in is still possible', function () {
    $appointment = $this->appointmentAt('12:30'); // opens at 11:30

    $this->actingAs($this->reception)->postJson(route('opd.checkin', $appointment))->assertStatus(422);
    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Booked);

    $this->actingAs($this->reception)->postJson(route('opd.walk-ins.store'), ['patient_id' => $appointment->patient_id, 'doctor_id' => $this->doctor->id])
        ->assertCreated();
    expect(Encounter::query()->count())->toBe(1);
});
