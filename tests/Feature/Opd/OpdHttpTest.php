<?php

use App\Enums\AppointmentStatus;
use App\Enums\EncounterStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Encounter;
use App\Models\Patient;
use App\Services\Opd\QueueService;
use Carbon\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Opd\OpdFixtures;

uses(OpdFixtures::class);

beforeEach(function () {
    $this->setUpOpd();
    $this->withoutVite();
});

/* ------------------------------ check-in ------------------------------ */

it('checks in over HTTP and is idempotent', function () {
    $appointment = $this->appointmentAt('10:15');

    $this->actingAs($this->reception)->postJson(route('opd.checkin', $appointment))
        ->assertOk()->assertJson(['token' => 'T-01', 'status' => 'waiting']);
    $this->actingAs($this->reception)->postJson(route('opd.checkin', $appointment))
        ->assertOk()->assertJson(['token' => 'T-01']);

    expect(Encounter::query()->count())->toBe(1)
        ->and($appointment->fresh()->status)->toBe(AppointmentStatus::CheckedIn);

    // Inertia / form posts get a redirect back with a flash message (no patient name in it).
    $second = $this->appointmentAt('10:30');
    $this->actingAs($this->reception)->from('/opd/desk')->post(route('opd.checkin', $second))
        ->assertRedirect('/opd/desk')->assertSessionHas('success', 'Checked in. Token T-02.');
});

it('returns 422 with the rule that refused the check-in', function () {
    $tooEarly = $this->appointmentAt('12:00');

    $this->actingAs($this->reception)->postJson(route('opd.checkin', $tooEarly))
        ->assertUnprocessable()->assertJsonValidationErrors('appointment_id');
});

it('registers walk-ins and blocks duplicates', function () {
    $patient = $this->patient();
    $payload = ['patient_id' => $patient->id, 'doctor_id' => $this->doctor->id];

    $this->actingAs($this->reception)->postJson(route('opd.walk-ins.store'), $payload)
        ->assertCreated()->assertJson(['token' => 'T-01']);
    $this->actingAs($this->reception)->postJson(route('opd.walk-ins.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('patient_id');

    expect(Encounter::query()->count())->toBe(1);
});

it('refuses check-in and walk-in for a patient or appointment of another branch', function () {
    $other = $this->otherBranch();
    [$foreignAppointment, $foreignPatient] = $this->asSystem(function () use ($other) {
        $doctor = $this->staff('doctor', $other);
        $patient = Patient::factory()->create(['branch_id' => $other->id]);
        $appointment = $this->appointmentAt('10:15', ['branch_id' => $other->id, 'doctor_id' => $doctor->id, 'patient_id' => $patient->id]);

        return [$appointment, $patient];
    });

    $this->actingAs($this->reception)->postJson(route('opd.checkin', $foreignAppointment))->assertNotFound();
    $this->actingAs($this->reception)->postJson(route('opd.walk-ins.store'), ['patient_id' => $foreignPatient->id, 'doctor_id' => $this->doctor->id])
        ->assertUnprocessable()->assertJsonValidationErrors('patient_id');

    expect(Encounter::acrossBranches()->count())->toBe(0);
});

/* --------------------------- permission matrix ------------------------ */

it('enforces the permission matrix on every OPD route', function (string $role, array $expected) {
    $user = $role === 'doctor' ? $this->doctor : ($role === 'receptionist' ? $this->reception : $this->staff($role));
    $appointment = $this->appointmentAt('10:15');
    $encounter = $this->queued(1, '09:30');
    $this->queued(2, '09:20');
    $walkIn = ['patient_id' => $this->patient()->id, 'doctor_id' => $this->doctor->id];

    $actual = [
        'checkin' => $this->actingAs($user)->postJson(route('opd.checkin', $appointment))->status(),
        'walk_in' => $this->actingAs($user)->postJson(route('opd.walk-ins.store'), $walkIn)->status(),
        'desk' => $this->actingAs($user)->get(route('opd.desk'))->status(),
        'queue' => $this->actingAs($user)->get(route('opd.queue'))->status(),
        'poll' => $this->actingAs($user)->getJson(route('opd.queue.poll'))->status(),
        'reorder' => $this->actingAs($user)->postJson(route('opd.encounters.reorder', $encounter), ['direction' => 'up', 'reason' => 'Elderly patient'])->status(),
        'call_in' => $this->actingAs($user)->postJson(route('opd.encounters.call-in', $encounter))->status(),
        'cancel' => $this->actingAs($user)->postJson(route('opd.encounters.cancel', $encounter), ['reason' => 'Patient left'])->status(),
    ];

    expect($actual)->toBe($expected);
})->with([
    'receptionist' => ['receptionist', ['checkin' => 200, 'walk_in' => 201, 'desk' => 200, 'queue' => 403, 'poll' => 200, 'reorder' => 200, 'call_in' => 403, 'cancel' => 200]],
    'doctor (own patient)' => ['doctor', ['checkin' => 403, 'walk_in' => 403, 'desk' => 403, 'queue' => 200, 'poll' => 200, 'reorder' => 403, 'call_in' => 200, 'cancel' => 403]],
    'nurse' => ['nurse', ['checkin' => 403, 'walk_in' => 403, 'desk' => 200, 'queue' => 403, 'poll' => 200, 'reorder' => 403, 'call_in' => 403, 'cancel' => 403]],
    'lab_technician' => ['lab_technician', ['checkin' => 403, 'walk_in' => 403, 'desk' => 403, 'queue' => 403, 'poll' => 403, 'reorder' => 403, 'call_in' => 403, 'cancel' => 403]],
    'pharmacist' => ['pharmacist', ['checkin' => 403, 'walk_in' => 403, 'desk' => 403, 'queue' => 403, 'poll' => 403, 'reorder' => 403, 'call_in' => 403, 'cancel' => 403]],
    'billing' => ['billing', ['checkin' => 403, 'walk_in' => 403, 'desk' => 403, 'queue' => 403, 'poll' => 403, 'reorder' => 403, 'call_in' => 403, 'cancel' => 403]],
    'admin' => ['admin', ['checkin' => 403, 'walk_in' => 403, 'desk' => 403, 'queue' => 403, 'poll' => 403, 'reorder' => 403, 'call_in' => 403, 'cancel' => 403]],
]);

/* ----------------------- doctor queue isolation ----------------------- */

it('never shows a doctor another doctor\'s queue', function () {
    $other = $this->staff('doctor');
    $mine = $this->queued(1, '09:30');
    $theirs = $this->queued(1, '09:20', null, ['doctor_id' => $other->id]);

    $this->actingAs($this->doctor)->get(route('opd.queue'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('hms/doctor/Queue')
            ->where('doctor.id', (string) $this->doctor->id)
            ->has('queue', 1)
            ->where('queue.0.encounter_id', (string) $mine->id)
            ->where('endpoints.poll', route('opd.queue.poll', [], false)));

    $this->actingAs($this->doctor)->get(route('opd.queue', ['doctor_id' => $other->id]))->assertForbidden();
    $this->actingAs($this->doctor)->getJson(route('opd.queue.poll', ['doctor_id' => $other->id]))->assertForbidden();
    $this->actingAs($this->doctor)->getJson(route('opd.queue.poll', ['desk' => 1]))
        ->assertOk()->assertJsonCount(1, 'entries')->assertJsonPath('entries.0.encounter_id', (string) $mine->id);

    // Nor call in someone else's patient.
    $this->actingAs($this->doctor)->postJson(route('opd.encounters.call-in', $theirs))->assertForbidden();
    expect($theirs->fresh()->status)->toBe(EncounterStatus::Waiting);
});

it('lets a doctor call in their own waiting patient via the state machine', function () {
    $mine = $this->queued(1, '09:30');

    $this->actingAs($this->doctor)->postJson(route('opd.encounters.call-in', $mine))->assertOk()->assertJson(['status' => 'in_consult']);
    $this->actingAs($this->doctor)->postJson(route('opd.encounters.call-in', $mine))->assertUnprocessable();

    expect($mine->fresh()->status)->toBe(EncounterStatus::InConsult)
        ->and(AuditLog::query()->where('action', 'queue.called_in')->count())->toBe(1);
});

/* --------------------------- branch isolation ------------------------- */

it('keeps queues and encounters of other branches invisible', function () {
    $other = $this->otherBranch();
    $foreign = $this->asSystem(function () use ($other) {
        $doctor = $this->staff('doctor', $other);

        return Encounter::factory()->create(['branch_id' => $other->id, 'doctor_id' => $doctor->id, 'token_date' => '2026-12-15']);
    });
    $local = $this->queued(1, '09:30');

    $this->actingAs($this->reception)->postJson(route('opd.encounters.reorder', $foreign), ['direction' => 'up', 'reason' => 'Some reason'])->assertNotFound();
    $this->actingAs($this->reception)->postJson(route('opd.encounters.cancel', $foreign), ['reason' => 'Some reason'])->assertNotFound();
    $this->actingAs($this->reception)->getJson(route('opd.queue.poll', ['doctor_id' => $foreign->doctor_id]))->assertNotFound();

    $this->actingAs($this->reception)->getJson(route('opd.queue.poll'))
        ->assertOk()->assertJsonCount(1, 'entries')->assertJsonPath('entries.0.encounter_id', (string) $local->id);

    $this->actingAs($this->reception)->get(route('opd.desk'))
        ->assertInertia(fn (Assert $page) => $page->has('doctors', 1)->where('doctors.0.id', (string) $this->doctor->id));
});

/* ------------------------------- reorder ------------------------------ */

it('requires a reason to reorder or cancel over HTTP', function () {
    $this->queued(1, '09:20');
    $second = $this->queued(2, '09:30');

    $this->actingAs($this->reception)->postJson(route('opd.encounters.reorder', $second), ['direction' => 'up'])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($this->reception)->postJson(route('opd.encounters.reorder', $second), ['direction' => 'up', 'reason' => 'abc'])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($this->reception)->postJson(route('opd.encounters.reorder', $second), ['reason' => 'Elderly patient'])
        ->assertUnprocessable();
    $this->actingAs($this->reception)->postJson(route('opd.encounters.cancel', $second), [])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');

    $this->actingAs($this->reception)->postJson(route('opd.encounters.reorder', $second), ['direction' => 'up', 'reason' => 'Elderly patient'])->assertOk();
    expect(app(QueueService::class)->forDoctor($this->doctor, '2026-12-15')->first()->id)->toBe($second->id);
});

/* ------------------------------- polling ------------------------------ */

it('answers 304 to an unchanged poll and 200 once the queue changes', function () {
    $this->queued(1, '09:30');

    $first = $this->actingAs($this->doctor)->getJson(route('opd.queue.poll'))->assertOk();
    $etag = $first->headers->get('ETag');
    $version = $first->json('version');
    expect($etag)->toBe('"'.$version.'"');

    $this->actingAs($this->doctor)->getJson(route('opd.queue.poll'), ['If-None-Match' => $etag])->assertStatus(304)->assertNoContent(304);
    $this->actingAs($this->doctor)->getJson(route('opd.queue.poll', ['since' => $version]))->assertStatus(304);

    $this->actingAs($this->reception)->postJson(route('opd.walk-ins.store'), ['patient_id' => $this->patient()->id, 'doctor_id' => $this->doctor->id])->assertCreated();

    $this->actingAs($this->doctor)->getJson(route('opd.queue.poll'), ['If-None-Match' => $etag])
        ->assertOk()->assertJsonCount(2, 'entries');
});

it('returns only minimal, non-clinical fields when polling', function () {
    $e = $this->queued(1, '09:30');
    $patient = $e->patient;

    $response = $this->actingAs($this->doctor)->getJson(route('opd.queue.poll'))->assertOk();

    expect(array_keys($response->json('entries.0')))->toBe(['encounter_id', 'doctor_id', 'position', 'token', 'status', 'display_name', 'age_sex', 'waiting_minutes'])
        ->and($response->json('entries.0.waiting_minutes'))->toBe(30)
        ->and($response->getContent())->not->toContain($patient->uhid)
        ->not->toContain($patient->mobile)
        ->not->toContain($patient->name);
});

/* -------------------------------- audit ------------------------------- */

it('writes audit rows with ids only, never names or mobiles', function () {
    $appointment = $this->appointmentAt('09:45');
    $walkInPatient = $this->patient();
    $this->actingAs($this->reception)->postJson(route('opd.checkin', $appointment))->assertOk();
    $this->actingAs($this->reception)->postJson(route('opd.walk-ins.store'), ['patient_id' => $walkInPatient->id, 'doctor_id' => $this->doctor->id])->assertCreated();
    $walkIn = Encounter::query()->where('patient_id', $walkInPatient->id)->sole();
    $this->actingAs($this->reception)->postJson(route('opd.encounters.reorder', $walkIn), ['direction' => 'up', 'reason' => 'Elderly patient'])->assertOk();
    $this->actingAs($this->reception)->get(route('opd.desk'))->assertOk();

    $rows = AuditLog::query()->whereIn('action', ['opd.checked_in', 'queue.reordered', 'opd.desk.viewed'])->orderBy('id')->get();
    expect($rows->pluck('action')->sort()->values()->all())->toBe(['opd.checked_in', 'opd.checked_in', 'opd.desk.viewed', 'queue.reordered']);

    $dump = $rows->map(fn (AuditLog $r) => json_encode($r->getAttributes()))->implode("\n");
    foreach ([$appointment->patient, $walkInPatient] as $p) {
        expect($dump)->not->toContain($p->name)->not->toContain($p->mobile)->not->toContain($p->uhid);
    }

    $checkIn = $rows->firstWhere('action', 'opd.checked_in');
    expect($checkIn->metadata)->toMatchArray([
        'source' => 'appointment',
        'appointment_id' => $appointment->id,
        'patient_id' => $appointment->patient_id,
        'doctor_id' => $this->doctor->id,
        'queue_number' => 1,
    ]);
});

/* -------------------------------- pages ------------------------------- */

it('renders the OPD desk with appointments, queues, waits and endpoints', function () {
    $booked = $this->appointmentAt('09:15'); // Slot end plus the 30-minute no-show grace.
    $later = $this->appointmentAt('11:00');
    $this->actingAs($this->reception)->postJson(route('opd.checkin', $later))->assertOk();

    $this->actingAs($this->reception)->get(route('opd.desk', ['doctor_id' => $this->doctor->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('hms/reception/OpdDesk')
            ->where('date', '2026-12-15')
            ->where('selected_doctor_id', (string) $this->doctor->id)
            ->has('appointments', 2)
            ->where('appointments.0.id', (string) $booked->id)
            ->where('appointments.0.is_overdue', true)
            ->where('appointments.0.check_in_opens_at', fn ($v) => Carbon::parse($v)->equalTo($booked->slot_start->copy()->subMinutes(60)))
            ->where('appointments.1.status', 'checked_in')
            ->where('appointments.1.token', 'T-01')
            ->has('queues', 1)
            ->where('queues.0.summary.waiting', 1)
            ->where('queues.0.summary.avg_wait_minutes', 0)
            ->where('endpoints.check_in', '/appointments/{appointment}/check-in')
            ->where('endpoints.reorder', '/opd/encounters/{encounter}/reorder')
            ->where('polling_interval_seconds', 15));
});

it('remembers the selected desk doctor', function () {
    $other = $this->staff('doctor');

    $this->actingAs($this->reception)->post(route('opd.desk.select-doctor'), ['doctor_id' => $other->id])->assertRedirect(route('opd.desk'));
    $this->actingAs($this->reception)->get(route('opd.desk'))
        ->assertInertia(fn (Assert $page) => $page->where('selected_doctor_id', (string) $other->id));

    $this->actingAs($this->reception)->post(route('opd.desk.select-doctor'), ['doctor_id' => 999999])->assertNotFound();
});

it('keeps appointments of other days and cancelled ones off the desk', function () {
    $this->appointmentAt('10:00', [], '2026-12-16');
    $this->appointmentAt('10:00', ['status' => 'cancelled']);
    $today = $this->appointmentAt('10:30');

    $this->actingAs($this->reception)->get(route('opd.desk'))
        ->assertInertia(fn (Assert $page) => $page->has('appointments', 1)->where('appointments.0.id', (string) $today->id));

    expect(Appointment::query()->count())->toBe(3);
});
