<?php

use App\Enums\EncounterStatus;
use App\Models\Appointment;
use App\Models\Encounter;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Opd\OpdFixtures;

uses(OpdFixtures::class);

beforeEach(function () {
    $this->setUpOpd();
    $this->withoutVite();
});

it('shows reception today counts', function () {
    $this->appointmentAt('10:30');                                  // booked
    $this->appointmentAt('10:45', ['status' => 'no_show']);
    $this->appointmentAt('11:00', ['status' => 'cancelled']);
    $this->queued(1, '09:20');                                      // walk-in waiting
    $this->queued(2, '09:25', '09:30');                             // appointment, waiting (appointment row is checked_in)
    $this->queued(3, '09:35', attrs: ['status' => EncounterStatus::InConsult]);
    $this->queued(4, '09:36', attrs: ['status' => EncounterStatus::Completed]);

    $this->actingAs($this->reception)->get('/dashboards/reception')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboards/Reception')
            ->where('stats.date', '2026-12-15')
            ->where('stats.appointments.booked', 1)
            ->where('stats.appointments.no_show', 1)
            ->where('stats.appointments.cancelled', 1)
            ->where('stats.appointments.checked_in', 1)
            ->where('stats.walk_ins', 3)
            ->where('stats.waiting', 2)
            ->where('stats.in_consult', 1)
            ->where('stats.completed', 1));
});

it('does not count another branch or another day on reception', function () {
    $other = $this->otherBranch();
    $this->asSystem(function () use ($other) {
        Encounter::factory()->create(['branch_id' => $other->id, 'token_date' => '2026-12-15', 'token_no' => 1]);
        Appointment::factory()->create([
            'branch_id' => $other->id,
            'slot_start' => $this->ist('11:00')->utc(),
            'slot_end' => $this->ist('11:15')->utc(),
        ]);
    });
    $this->queued(1, '09:20', attrs: ['token_date' => '2026-12-14']);

    $this->actingAs($this->reception)->get('/dashboards/reception')
        ->assertInertia(fn (Assert $page) => $page
            ->where('stats.waiting', 0)
            ->where('stats.walk_ins', 0)
            ->where('stats.appointments.booked', 0));
});

it('shows the doctor only their own queue and the next waiting patient, in queue order', function () {
    $this->queued(1, '09:20', attrs: ['status' => EncounterStatus::InConsult]);
    $second = $this->queued(2, '09:25');
    $this->queued(3, '09:35');
    $this->queued(4, '09:40', attrs: ['status' => EncounterStatus::Completed, 'completed_at' => now()]);

    $otherDoctor = $this->staff('doctor');
    $this->queued(5, '09:30', attrs: ['doctor_id' => $otherDoctor->id]);

    $this->actingAs($this->doctor)->get('/dashboards/doctor')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboards/Doctor')
            ->where('stats.waiting', 2)
            ->where('stats.in_consult', 1)
            ->where('stats.completed', 1)
            ->where('stats.next.token', 'T-02')
            ->where('stats.next.patient', $second->patient->name));
});

it('shows no next patient when nobody is waiting', function () {
    $this->actingAs($this->doctor)->get('/dashboards/doctor')
        ->assertInertia(fn (Assert $page) => $page->where('stats.next', null)->where('stats.waiting', 0));
});

it('shows the nurse the vitals queue size', function () {
    $nurse = $this->staff('nurse');
    $this->queued(1, '09:20');
    $this->queued(2, '09:25');
    $this->queued(3, '09:30', attrs: ['status' => EncounterStatus::InConsult]);

    $this->actingAs($nurse)->get('/dashboards/nurse')
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboards/Nurse')
            ->where('stats.waiting_for_vitals', 2)
            ->where('stats.in_consult', 1)
            ->where('stats.checked_in_today', 3));
});

it('shows the admin account and security counts without any patient data', function () {
    $admin = $this->staff('admin');
    $this->staff('billing');                                                // 2FA required, not enrolled
    $temp = User::factory()->withRoles('nurse')->inBranch($this->branch)->create(['must_change_password' => true]);
    User::factory()->withRoles('nurse')->inBranch($this->branch)->inactive()->create();
    $this->queued(1, '09:20');

    $response = $this->actingAs($admin)->get('/dashboards/admin');

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('dashboards/Admin')
        ->where('stats.deactivated_staff', 1)
        ->where('stats.awaiting_first_login', 1)
        ->where('stats.two_factor_pending', fn ($n) => $n >= 2)          // admin and billing, plus the doctor/others
        ->has('stats.audit_events_today')
        ->missing('stats.waiting')
        ->missing('stats.next'));

    expect($temp->must_change_password)->toBeTrue();
});

it('keeps every dashboard behind its role', function () {
    $this->actingAs($this->reception)->get('/dashboards/doctor')->assertForbidden();
    $this->actingAs($this->doctor)->get('/dashboards/admin')->assertForbidden();
    $this->actingAs($this->doctor)->get('/dashboards/reception')->assertForbidden();
});
