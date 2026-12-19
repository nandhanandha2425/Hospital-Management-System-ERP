<?php

use App\Enums\AppointmentStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW, 'UTC'));
    $this->branch = F::branch();
    $this->doctor = F::doctor();
    $this->reception = F::user('receptionist');
    $this->patient = F::patient();
    F::schedule($this->doctor);
});

function bookedAppointment(array $attributes = []): Appointment
{
    $start = CarbonImmutable::parse($attributes['start'] ?? F::at('09:00'));
    unset($attributes['start']);

    return Appointment::factory()->create($attributes + [
        'branch_id' => test()->branch->id,
        'patient_id' => test()->patient->id,
        'doctor_id' => test()->doctor->id,
        'slot_start' => $start,
        'slot_end' => $start->addMinutes(15),
    ]);
}

function inertiaGet(User $user, string $url)
{
    $version = (new HandleInertiaRequests)->version(Request::create($url));

    return test()->actingAs($user)->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version ?? '']);
}

// ------------------------------------------------------- permission matrix

dataset('roles', ['receptionist', 'doctor', 'nurse', 'billing', 'lab_technician', 'pharmacist', 'admin']);

$viewers = ['receptionist', 'doctor', 'nurse', 'billing'];

it('guards GET /appointments, /doctors and /appointments/slots with appointments.view', function (string $role) use ($viewers) {
    $user = F::user($role);
    $doctorId = $role === 'doctor' ? $user->id : $this->doctor->id;
    $slots = '/appointments/slots?doctor_id='.$doctorId.'&date='.F::DAY;
    $allowed = in_array($role, $viewers, true);

    foreach (['/appointments', '/doctors', $slots] as $url) {
        $response = $this->actingAs($user)->getJson($url);
        $allowed ? $response->assertOk() : $response->assertForbidden();
    }
})->with('roles');

it('guards POST /appointments with appointments.create', function (string $role) {
    $user = F::user($role);

    $response = $this->actingAs($user)->postJson('/appointments', [
        'patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => F::at('09:00'), 'visit_type' => 'new',
    ]);

    $role === 'receptionist' ? $response->assertCreated() : $response->assertForbidden();
})->with('roles');

it('guards cancel (appointments.cancel), reschedule (appointments.edit) and no-show (appointments.edit)', function (string $role) {
    $user = F::user($role);
    $appointment = bookedAppointment();
    $allowed = $role === 'receptionist';

    $cancel = $this->actingAs($user)->postJson("/appointments/{$appointment->id}/cancel", ['reason' => 'Patient request']);
    $reschedule = $this->actingAs($user)->postJson("/appointments/{$appointment->id}/reschedule", ['slot_start' => F::at('09:30'), 'reason' => 'Patient request']);
    $noShow = $this->actingAs($user)->postJson("/appointments/{$appointment->id}/no-show");

    if ($allowed) {
        expect($cancel->status())->toBe(200)->and($reschedule->status())->toBe(409)->and($noShow->status())->toBe(409);
    } else {
        $cancel->assertForbidden();
        $reschedule->assertForbidden();
        $noShow->assertForbidden();
        expect($appointment->fresh()->status)->toBe(AppointmentStatus::Booked);
    }
})->with('roles');

it('guards the admin schedule screens with users.manage', function (string $role) {
    $user = F::user($role);
    $schedule = F::schedule($this->doctor, ['weekday' => 5]);
    $body = ['doctor_id' => $this->doctor->id, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '10:00', 'slot_minutes' => 15];
    $allowed = $role === 'admin';

    $responses = [
        $this->actingAs($user)->getJson('/admin/doctor-schedules'),
        $this->actingAs($user)->postJson('/admin/doctor-schedules', $body),
        $this->actingAs($user)->putJson("/admin/doctor-schedules/{$schedule->id}", ['weekday' => 5, 'end_time' => '11:00'] + $body),
        $this->actingAs($user)->postJson("/admin/doctor-schedules/{$schedule->id}/deactivate"),
    ];

    foreach ($responses as $response) {
        $allowed ? expect($response->status())->toBeIn([200, 201]) : $response->assertForbidden();
    }
})->with('roles');

it('requires login', function () {
    $this->getJson('/appointments')->assertUnauthorized();
    $this->postJson('/appointments', [])->assertUnauthorized();
    $this->getJson('/doctors')->assertUnauthorized();
    $this->getJson('/admin/doctor-schedules')->assertUnauthorized();
    $this->get('/appointments')->assertRedirect('/login');
});

it('blocks a deactivated user', function () {
    $this->reception->forceFill(['is_active' => false])->save();

    $this->actingAs($this->reception)->getJson('/appointments')->assertUnauthorized();
});

// ----------------------------------------------------------------- listing

it('lists the day for reception with every doctor and filters by doctor', function () {
    $second = F::doctor();
    F::schedule($second);
    $mine = bookedAppointment();
    $theirs = bookedAppointment(['doctor_id' => $second->id, 'start' => F::at('09:15'), 'patient_id' => F::patient()->id]);
    bookedAppointment(['start' => F::at('09:30', '2026-12-17')]); // another day

    $all = $this->actingAs($this->reception)->getJson('/appointments?date='.F::DAY)->assertOk();
    expect(collect($all->json('data'))->pluck('id')->all())->toBe([(string) $mine->id, (string) $theirs->id]);

    $filtered = $this->actingAs($this->reception)->getJson('/appointments?date='.F::DAY."&doctor_id={$second->id}")->assertOk();
    expect(collect($filtered->json('data'))->pluck('id')->all())->toBe([(string) $theirs->id]);

    $row = $all->json('data.0');
    expect($row['slot_start'])->toBe('2026-12-16T09:00:00+05:30')
        ->and($row['patient']['uhid'])->toBe($this->patient->uhid)
        ->and($row['status'])->toBe('booked')
        ->and($row['is_overdue'])->toBeFalse()
        ->and($row)->not->toHaveKey('mobile');
});

it('shows a doctor only their own appointments, whatever the filter says', function () {
    $second = F::doctor();
    $mine = bookedAppointment();
    bookedAppointment(['doctor_id' => $second->id, 'start' => F::at('09:15'), 'patient_id' => F::patient()->id]);

    $response = $this->actingAs($this->doctor)->getJson('/appointments?date='.F::DAY."&doctor_id={$second->id}")->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([(string) $mine->id]);
    $this->actingAs($this->doctor)->getJson('/appointments/slots?doctor_id='.$second->id.'&date='.F::DAY)->assertForbidden();
});

it('defaults to today in the hospital timezone', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 19:00:00', 'UTC')); // 00:30 IST on the 16th

    $this->actingAs($this->reception)->getJson('/appointments')->assertOk()->assertJsonPath('date', '2026-12-16');
});

it('flags overdue booked appointments', function () {
    bookedAppointment();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 04:15:00', 'UTC'));

    $this->actingAs($this->reception)->getJson('/appointments?date='.F::DAY)->assertJsonPath('data.0.is_overdue', true);
});

it('validates the list filters', function () {
    $this->actingAs($this->reception)->getJson('/appointments?date=tomorrow')->assertJsonValidationErrors('date');
});

it('lists the doctors of the branch only', function () {
    $other = F::branch('BR2');
    F::doctor($other);
    F::user('nurse');

    $names = collect($this->actingAs($this->reception)->getJson('/doctors')->assertOk()->json('data'))->pluck('name');

    expect($names->all())->toBe([$this->doctor->name]);
    $this->actingAs($this->doctor)->getJson('/doctors')->assertJsonCount(1, 'data');
});

// ------------------------------------------------------------------- slots

it('returns the slot grid as JSON with offsets in the hospital timezone', function () {
    bookedAppointment(['start' => F::at('09:15')]);

    $response = $this->actingAs($this->reception)->getJson("/appointments/slots?doctor_id={$this->doctor->id}&date=".F::DAY)->assertOk();

    expect($response->json('timezone'))->toBe('Asia/Kolkata')
        ->and(collect($response->json('slots'))->map(fn ($s) => [$s['start'], $s['status']])->all())->toBe([
            ['2026-12-16T09:00:00+05:30', 'free'],
            ['2026-12-16T09:15:00+05:30', 'taken'],
            ['2026-12-16T09:30:00+05:30', 'free'],
            ['2026-12-16T09:45:00+05:30', 'free'],
        ]);
});

it('validates the slot query and rejects doctors outside the branch', function () {
    $this->actingAs($this->reception)->getJson('/appointments/slots')->assertJsonValidationErrors(['doctor_id', 'date']);

    $elsewhere = F::doctor(F::branch('BR2'));
    $this->actingAs($this->reception)->getJson("/appointments/slots?doctor_id={$elsewhere->id}&date=".F::DAY)->assertJsonValidationErrors('doctor_id');

    $nurse = F::user('nurse');
    $this->actingAs($this->reception)->getJson("/appointments/slots?doctor_id={$nurse->id}&date=".F::DAY)->assertJsonValidationErrors('doctor_id');
});

// ----------------------------------------------------------------- booking

it('books via POST /appointments and answers 409 for a slot that was just taken', function () {
    $payload = [
        'patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => '2026-12-16T09:15:00+05:30', 'visit_type' => 'follow_up', 'notes' => 'Bring old reports',
    ];

    $this->actingAs($this->reception)->postJson('/appointments', $payload)
        ->assertCreated()
        ->assertJsonPath('data.status', 'booked')
        ->assertJsonPath('data.visit_type', 'follow_up')
        ->assertJsonPath('data.slot_start', '2026-12-16T09:15:00+05:30');

    $appointment = Appointment::query()->sole();
    expect($appointment->slot_start->format('Y-m-d H:i:s'))->toBe('2026-12-16 03:45:00')
        ->and($appointment->notes)->toBe('Bring old reports')
        ->and($appointment->getRawOriginal('notes'))->not->toContain('Bring old reports');

    $second = F::patient();
    $this->actingAs($this->reception)->postJson('/appointments', ['patient_id' => $second->id] + $payload)
        ->assertStatus(409)
        ->assertJsonPath('errors.slot_start.0', 'That slot was just taken. Please choose another slot.');
    expect(Appointment::query()->count())->toBe(1);
});

it('redirects page requests after booking and flashes a message without patient data', function () {
    $response = $this->actingAs($this->reception)->post('/appointments', [
        'patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => F::at('09:00'), 'visit_type' => 'new',
    ]);

    $response->assertRedirect('/appointments?date='.F::DAY.'&doctor_id='.$this->doctor->id);
    expect(session('status'))->toBe('Appointment booked (16 Dec, 09:00 AM).')
        ->and(session('status'))->not->toContain($this->patient->name);
});

it('sends booking rule failures back to the form on page requests', function () {
    $payload = [
        'patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => F::at('09:00'), 'visit_type' => 'new',
    ];
    $this->actingAs($this->reception)->post('/appointments', $payload);

    $this->actingAs($this->reception)->from('/appointments/create')
        ->post('/appointments', ['patient_id' => F::patient()->id] + $payload)
        ->assertRedirect('/appointments/create')
        ->assertSessionHasErrors('slot_start');
});

it('validates the booking body', function () {
    $this->actingAs($this->reception)->postJson('/appointments', [
        'slot_start' => '2026-12-16 09:00', 'visit_type' => 'urgent',
    ])->assertJsonValidationErrors(['patient_id', 'doctor_id', 'slot_start', 'visit_type']);
});

it('answers 422 when a booking rule is broken', function () {
    $this->actingAs($this->reception)->postJson('/appointments', [
        'patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => F::at('11:00'), 'visit_type' => 'new',
    ])->assertStatus(422)->assertJsonValidationErrors('slot_start');
});

it('honours allow_same_day_repeat over HTTP', function () {
    $body = fn (string $time, array $extra = []) => [
        'patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => F::at($time), 'visit_type' => 'new',
    ] + $extra;

    $this->actingAs($this->reception)->postJson('/appointments', $body('09:00'))->assertCreated();
    $this->actingAs($this->reception)->postJson('/appointments', $body('09:30'))->assertStatus(422)->assertJsonValidationErrors('patient_id');
    $this->actingAs($this->reception)->postJson('/appointments', $body('09:30', ['allow_same_day_repeat' => true]))->assertCreated();
});

// ------------------------------------------------------ cancel / reschedule

it('cancels over HTTP with a mandatory reason and audits it', function () {
    $appointment = bookedAppointment();

    $this->actingAs($this->reception)->postJson("/appointments/{$appointment->id}/cancel", [])->assertJsonValidationErrors('reason');
    $this->actingAs($this->reception)->postJson("/appointments/{$appointment->id}/cancel", ['reason' => 'Patient is unwell'])
        ->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect($appointment->fresh()->slot_lock)->toBeNull();
    $entry = AuditLog::query()->where('action', 'appointment.cancelled')->sole();
    expect($entry->reason)->toBe('Patient is unwell')->and($entry->user_id)->toBe($this->reception->id);

    $this->actingAs($this->reception)->postJson("/appointments/{$appointment->id}/cancel", ['reason' => 'Again'])->assertStatus(409);
});

it('reschedules over HTTP and returns the new appointment', function () {
    $appointment = bookedAppointment();

    $response = $this->actingAs($this->reception)->postJson("/appointments/{$appointment->id}/reschedule", [
        'slot_start' => '2026-12-16T09:45:00+05:30', 'reason' => 'Doctor is late',
    ])->assertOk();

    expect($response->json('data.id'))->not->toBe((string) $appointment->id)
        ->and($response->json('data.slot_start'))->toBe('2026-12-16T09:45:00+05:30')
        ->and($appointment->fresh()->status)->toBe(AppointmentStatus::Cancelled);
});

it('marks a no-show over HTTP only after the grace period', function () {
    $appointment = bookedAppointment();

    $this->actingAs($this->reception)->postJson("/appointments/{$appointment->id}/no-show")->assertStatus(422);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 04:15:00', 'UTC'));
    $this->actingAs($this->reception)->postJson("/appointments/{$appointment->id}/no-show")->assertOk()->assertJsonPath('data.status', 'no_show');
    expect($appointment->fresh()->slot_lock)->toBeNull();
});

// --------------------------------------------------------- branch isolation

it('treats another branch\'s appointments as not found', function () {
    $other = F::branch('BR2');
    $foreignDoctor = F::doctor($other);
    $foreign = F::asSystem(fn () => Appointment::factory()->create([
        'branch_id' => $other->id, 'doctor_id' => $foreignDoctor->id, 'patient_id' => F::patient($other)->id,
        'slot_start' => CarbonImmutable::parse(F::at('09:00')), 'slot_end' => CarbonImmutable::parse(F::at('09:15')),
    ]));

    $this->actingAs($this->reception);
    $this->postJson("/appointments/{$foreign->id}/cancel", ['reason' => 'Not mine'])->assertNotFound();
    $this->postJson("/appointments/{$foreign->id}/reschedule", ['slot_start' => F::at('09:30'), 'reason' => 'Not mine'])->assertNotFound();
    $this->postJson("/appointments/{$foreign->id}/no-show")->assertNotFound();
    $this->getJson('/appointments?date='.F::DAY)->assertJsonCount(0, 'data');
    expect($foreign->fresh()->status)->toBe(AppointmentStatus::Booked);
});

it('does not let reception book a patient or doctor of another branch', function () {
    $other = F::branch('BR2');
    $foreignPatient = F::asSystem(fn () => F::patient($other));
    $foreignDoctor = F::doctor($other);
    F::asSystem(fn () => F::schedule($foreignDoctor, [], $other));

    $this->actingAs($this->reception)->postJson('/appointments', [
        'patient_id' => $foreignPatient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => F::at('09:00'), 'visit_type' => 'new',
    ])->assertStatus(422)->assertJsonValidationErrors('patient_id');

    $this->actingAs($this->reception)->postJson('/appointments', [
        'patient_id' => $this->patient->id, 'doctor_id' => $foreignDoctor->id,
        'slot_start' => F::at('09:00'), 'visit_type' => 'new',
    ])->assertStatus(422)->assertJsonValidationErrors('doctor_id');

    expect(Appointment::acrossBranches()->count())->toBe(0);
});

it('lets a user of two branches work in both', function () {
    $other = Branch::query()->firstOrCreate(['code' => 'BR2'], ['name' => 'Branch BR2', 'is_active' => true]);
    $this->reception->branches()->attach($other);
    $this->doctor->branches()->attach($other);
    $patient = F::asSystem(fn () => F::patient($other));
    F::asSystem(fn () => F::schedule($this->doctor, ['weekday' => 4], $other));

    $this->actingAs($this->reception->fresh())->postJson('/appointments', [
        'patient_id' => $patient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => F::at('09:00', '2026-12-17'), 'visit_type' => 'new',
    ])->assertCreated();

    expect(Appointment::acrossBranches()->sole()->branch_id)->toBe($other->id);
});

// ------------------------------------------------------------------- pages

it('renders the booking page through Inertia with static props only', function () {
    $appointment = bookedAppointment();

    inertiaGet($this->reception, '/appointments?date='.F::DAY)
        ->assertOk()
        ->assertJsonPath('component', 'hms/reception/BookAppointment')
        ->assertJsonPath('props.date', F::DAY)
        ->assertJsonPath('props.timezone', 'Asia/Kolkata')
        ->assertJsonPath('props.doctors.0.id', (string) $this->doctor->id)
        ->assertJsonPath('props.appointments.0.id', (string) $appointment->id)
        ->assertJsonPath('props.endpoints.slots', url('/appointments/slots'))
        ->assertJsonPath('props.endpoints.patient_search', url('/patients/search'));

    // The booking screen lists today's appointments (it used to say "0 on the list" whatever the day held).
    $today = bookedAppointment(['start' => F::at('11:00', '2026-12-15')]);

    inertiaGet($this->reception, '/appointments/create')->assertOk()->assertJsonPath('component', 'hms/reception/BookAppointment')
        ->assertJsonPath('props.date', '2026-12-15')
        ->assertJsonPath('props.appointments.0.id', (string) $today->id);
});

it('allows only front-desk roles to open the booking form', function () {
    inertiaGet($this->doctor, '/appointments/create')->assertForbidden();
    inertiaGet($this->reception, '/appointments/create')->assertOk();
});
