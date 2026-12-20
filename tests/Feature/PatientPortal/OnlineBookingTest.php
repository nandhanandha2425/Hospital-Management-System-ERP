<?php

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\EncounterStatus;
use App\Enums\VisitType;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\Department;
use App\Models\Encounter;
use App\Models\PatientAccount;
use App\Models\PatientAccountLink;
use App\Services\PatientPortal\PortalRecords;
use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\SchedulingException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\PatientPortal\PortalFixtures;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

uses(PortalFixtures::class);

beforeEach(function () {
    $this->setUpPortal();
    $this->account = $this->signUp('9876500142', 'Asha Verma', '1990-05-10');
    $this->patientId = (int) PatientAccountLink::acrossBranches()->sole()->patient_id;
});

function timesUrl(): string
{
    return '/patient/book/doctors/'.test()->doctor->id.'?branch='.test()->branch->id;
}

function bookOnline(string $time): TestResponse
{
    return test()->post('/patient/book', ['doctor_id' => test()->doctor->id, 'branch_id' => test()->branch->id, 'slot_start' => F::at($time)]);
}

function staffBooking(string $time): TestResponse
{
    $other = F::patient();

    return test()->actingAs(test()->reception)->postJson('/appointments', [
        'patient_id' => $other->id, 'doctor_id' => test()->doctor->id, 'slot_start' => F::at($time), 'visit_type' => 'new',
    ]);
}

it('lists bookable doctors with specialty, branch and the earliest free time, and filters them', function () {
    $cardio = F::doctor();
    $cardio->forceFill(['name' => 'Dr. Rohan Mehta', 'department_id' => Department::query()->firstOrCreate(['name' => 'Cardiology'])->id])->save();
    F::schedule($cardio, ['start_time' => '11:00:00', 'end_time' => '12:00:00']);
    F::doctor(); // a doctor with no schedule is not bookable online

    $this->get('/patient/book')->assertOk()->assertInertia(fn (Assert $page) => $page->component('patient/book/ChooseDoctor')
        ->has('doctors', 2)
        ->where('doctors.0.name', 'Dr. Kavya Iyer')
        ->where('doctors.0.specialty', 'General Medicine')
        ->where('doctors.0.branch', $this->branch->name)
        ->where('doctors.0.earliest_label', 'Tomorrow, 9:00 AM')
        ->where('doctors.1.name', 'Dr. Rohan Mehta')
        ->where('doctors.1.earliest_label', 'Tomorrow, 11:00 AM')
        ->has('options.specialties', 2)
        ->where('notice', null));

    $this->get('/patient/book?q=kavya')->assertInertia(fn (Assert $page) => $page->has('doctors', 1)->where('doctors.0.name', 'Dr. Kavya Iyer'));
    $this->get('/patient/book?specialty='.$cardio->department_id)->assertInertia(fn (Assert $page) => $page->has('doctors', 1)->where('doctors.0.name', 'Dr. Rohan Mehta'));
    $this->get('/patient/book?q=nobody')->assertInertia(fn (Assert $page) => $page->has('doctors', 0));
});

it('shows the same free times as Reception, without the ones already booked', function () {
    staffBooking('09:00')->assertCreated();
    $this->signInAs($this->account); // the staff request above signed the patient out of this browser session

    $this->get(timesUrl())->assertOk()->assertInertia(fn (Assert $page) => $page->component('patient/book/PickTime')
        ->where('date', F::DAY)
        ->where('days.0.date', F::DAY)
        ->where('days.0.free', 3)
        ->where('slots', fn ($slots) => collect($slots)->pluck('label')->all() === ['9:15 AM', '9:30 AM', '9:45 AM']));

    // Reception's own slot grid agrees.
    $grid = $this->actingAs($this->reception)->getJson('/appointments/slots?doctor_id='.$this->doctor->id.'&date='.F::DAY)->json('slots');
    expect(collect($grid)->where('status', 'free')->count())->toBe(3);
});

it('books online end to end: confirmation, dashboard, Reception list, check-in and token', function () {
    $this->get('/patient/book/doctors/'.$this->doctor->id.'/review?branch='.$this->branch->id.'&start='.urlencode(F::at('09:15')))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('patient/book/Review')
            ->where('patient.name', 'Asha Verma')
            ->where('slot.time_label', '9:15 AM')
            ->where('slot.date_label', 'Wednesday, 16 December 2026')
            ->where('visit_type', 'New visit')
            ->where('notice', null));

    $response = bookOnline('09:15');
    $appointment = Appointment::acrossBranches()->sole();
    $response->assertRedirect("/patient/appointments/{$appointment->id}");

    expect($appointment->source)->toBe(AppointmentSource::PatientPortal)
        ->and($appointment->created_by)->toBeNull()
        ->and($appointment->patient_account_id)->toBe($this->account->id)
        ->and($appointment->patient_id)->toBe($this->patientId)
        ->and($appointment->status)->toBe(AppointmentStatus::Booked)
        ->and($appointment->visit_type)->toBe(VisitType::New)
        ->and($appointment->slot_lock)->toBe(AppointmentService::slotLock($this->doctor->id, CarbonImmutable::parse(F::at('09:15'))));

    $reference = PortalRecords::reference($appointment->id);
    $this->get("/patient/appointments/{$appointment->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('patient/AppointmentShow')
        ->where('just_booked', true)
        ->where('appointment.reference', $reference)
        ->where('appointment.doctor', 'Dr. Kavya Iyer')
        ->where('appointment.specialty', 'General Medicine')
        ->where('appointment.branch', $this->branch->name)
        ->where('appointment.date_label', 'Wednesday, 16 December 2026')
        ->where('appointment.time_label', '9:15 AM')
        ->where('appointment.status_label', 'Booked'));
    $this->get('/patient')->assertInertia(fn (Assert $page) => $page->where('next_appointment.reference', $reference));

    $audit = AuditLog::query()->where('action', 'appointment.created')->sole();
    expect($audit->user_id)->toBeNull()
        ->and($audit->metadata['patient_account_id'])->toBe($this->account->id)
        ->and($audit->metadata['source'])->toBe('patient_portal');

    // Reception's existing list shows it, marked as booked online.
    $row = collect($this->actingAs($this->reception)->getJson('/appointments?date='.F::DAY)->json('data'))->firstWhere('id', (string) $appointment->id);
    expect($row['patient']['uhid'])->not->toBeEmpty()
        ->and($row['status'])->toBe('booked')
        ->and($row['booked_online'])->toBeTrue();

    // On the day, Reception checks the patient in and issues the queue token.
    $this->travelTo(CarbonImmutable::parse(F::at('08:50')));
    $this->actingAs($this->reception)->get('/opd/desk')->assertInertia(fn (Assert $page) => $page
        ->where('appointments.0.id', (string) $appointment->id)
        ->where('appointments.0.booked_online', true));
    $this->actingAs($this->reception)->postJson(route('opd.checkin', $appointment))->assertOk()->assertJson(['token' => 'T-01']);

    $this->signInAs($this->account);
    $this->get("/patient/appointments/{$appointment->id}")->assertInertia(fn (Assert $page) => $page
        ->where('appointment.status_label', 'Checked in')
        ->where('appointment.token', 'T-01'));

    // The doctor sees the patient and signs the visit: it is no longer the patient's next appointment.
    $encounter = Encounter::acrossBranches()->where('appointment_id', $appointment->id)->sole();
    Auth::guard('patient')->logout();
    $this->actingAs($this->doctor)->post("/opd/encounters/{$encounter->id}/consultation/open")->assertRedirect();
    $consultation = Consultation::acrossBranches()->where('encounter_id', $encounter->id)->sole();
    $this->actingAs($this->doctor)->post("/consultations/{$consultation->id}/sign", ['diagnosis' => 'Synthetic review'])->assertRedirect();
    expect($encounter->fresh()->status)->toBe(EncounterStatus::Completed);

    $this->signInAs($this->account);
    $this->get('/patient')->assertInertia(fn (Assert $page) => $page->where('next_appointment', null));
    $this->get('/patient/appointments')->assertInertia(fn (Assert $page) => $page
        ->where('upcoming', [])
        ->where('past.0.id', (string) $appointment->id)
        ->where('past.0.status', 'completed')
        ->where('past.0.status_label', 'Completed')
        ->where('past.0.token', 'T-01'));
});

it('reports a slot Reception just took, and reloads the free times', function () {
    $this->get(timesUrl())->assertInertia(fn (Assert $page) => $page->has('slots', 4));
    staffBooking('09:00')->assertCreated();
    $this->signInAs($this->account);

    bookOnline('09:00')->assertRedirect(timesUrl().'&date='.F::DAY)
        ->assertSessionHas('conflict', 'Sorry, that time was just booked by someone else. Here are the times still free.');

    $this->get(timesUrl().'&date='.F::DAY)->assertInertia(fn (Assert $page) => $page
        ->where('conflict', 'Sorry, that time was just booked by someone else. Here are the times still free.')
        ->where('slots', fn ($slots) => ! collect($slots)->contains('label', '9:00 AM')));

    expect(Appointment::acrossBranches()->where('source', 'patient_portal')->count())->toBe(0);
});

it('stops Reception from double-booking a slot the patient just booked online', function () {
    bookOnline('09:00')->assertRedirect();

    staffBooking('09:00')->assertStatus(409)->assertJson(['message' => 'That slot was just taken. Please choose another slot.']);
    expect(Appointment::acrossBranches()->whereNotNull('slot_lock')->count())->toBe(1);
});

it('turns a lost race on the database lock into the same clear message', function () {
    // Another booking lands between the availability check and the insert.
    Appointment::creating(function (Appointment $appointment) {
        if ($appointment->source === AppointmentSource::PatientPortal) {
            DB::table('appointments')->insert([
                'branch_id' => $appointment->branch_id, 'patient_id' => F::patient()->id, 'doctor_id' => $appointment->doctor_id,
                'slot_start' => $appointment->slot_start, 'slot_end' => $appointment->slot_end, 'visit_type' => 'new',
                'status' => 'booked', 'slot_lock' => $appointment->slot_lock, 'created_by' => test()->reception->id,
                'source' => 'staff', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });

    bookOnline('09:30')->assertSessionHas('conflict', 'Sorry, that time was just booked by someone else. Here are the times still free.');
    expect(Appointment::acrossBranches()->where('source', 'patient_portal')->count())->toBe(0);
});

it('sends the patient back to the times when the reviewed slot was taken meanwhile', function () {
    staffBooking('09:45')->assertCreated();
    $this->signInAs($this->account);

    $this->get('/patient/book/doctors/'.$this->doctor->id.'/review?branch='.$this->branch->id.'&start='.urlencode(F::at('09:45')))
        ->assertRedirect(timesUrl().'&date='.F::DAY)
        ->assertSessionHas('conflict', 'Sorry, that time was just booked by someone else. Please choose another time.');
});

it('validates the slot on the server', function () {
    bookOnline('09:07')->assertSessionHasErrors(['slot_start' => 'The doctor has no schedule covering that time.']);
    $this->post('/patient/book', ['doctor_id' => $this->doctor->id, 'branch_id' => $this->branch->id, 'slot_start' => 'not a time'])
        ->assertSessionHasErrors('slot_start');
    $this->post('/patient/book', ['doctor_id' => 999999, 'branch_id' => $this->branch->id, 'slot_start' => F::at('09:00')])->assertNotFound();

    $this->travelTo(CarbonImmutable::parse(F::at('09:20')));
    $this->signInAs($this->account);
    bookOnline('09:15')->assertSessionHasErrors(['slot_start' => 'That slot is in the past.']);

    expect(Appointment::acrossBranches()->count())->toBe(0);
});

it('allows one appointment per doctor per day and a limited number of upcoming online bookings', function () {
    bookOnline('09:00')->assertRedirect();
    bookOnline('09:30')->assertSessionHasErrors(['slot_start' => 'You already have an appointment with this doctor on that day.']);

    config(['hms.patient_portal.max_upcoming_online' => 1]);
    $second = F::doctor();
    F::schedule($second);
    $this->post('/patient/book', ['doctor_id' => $second->id, 'branch_id' => $this->branch->id, 'slot_start' => F::at('09:30')])
        ->assertSessionHasErrors(['slot_start' => 'You already have 1 upcoming appointments booked online. To change one, please call Reception.']);
    expect(Appointment::acrossBranches()->count())->toBe(1);
});

it('books a follow-up when the patient has already seen this doctor', function () {
    Encounter::factory()->create([
        'branch_id' => $this->branch->id, 'patient_id' => $this->patientId, 'doctor_id' => $this->doctor->id,
        'status' => EncounterStatus::Completed, 'token_date' => '2026-12-01',
    ]);

    bookOnline('09:00')->assertRedirect();
    expect(Appointment::acrossBranches()->sole()->visit_type)->toBe(VisitType::FollowUp);
});

it('hides doctors who cannot be booked online', function () {
    $inactive = F::doctor();
    F::schedule($inactive);
    $inactive->forceFill(['is_active' => false])->save();

    $this->get('/patient/book/doctors/'.$inactive->id.'?branch='.$this->branch->id)->assertNotFound();
    $this->get('/patient/book/doctors/'.$this->doctor->id.'?branch=999')->assertNotFound();
    $this->get('/patient/book')->assertInertia(fn (Assert $page) => $page->has('doctors', 1));
});

it('keeps staff booking working for Reception', function () {
    staffBooking('09:00')->assertCreated()->assertJsonPath('data.booked_online', false);

    $appointment = Appointment::acrossBranches()->sole();
    expect($appointment->source)->toBe(AppointmentSource::Staff)
        ->and($appointment->created_by)->toBe($this->reception->id)
        ->and($appointment->patient_account_id)->toBeNull();
});

it('does not let a patient book for a record they do not own', function () {
    $stranger = F::patient();

    expect(fn () => app(AppointmentService::class)->bookOnline(
        PatientAccount::query()->findOrFail($this->account->id), $stranger->id, $this->doctor->id, CarbonImmutable::parse(F::at('09:00')),
    ))->toThrow(SchedulingException::class, 'This booking is not available for your account.');
});
