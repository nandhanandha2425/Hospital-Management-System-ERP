<?php

use App\Enums\EncounterStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\Vital;
use App\Services\Patients\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

it('hands a patient from scheduling through check-in, vitals, a signed consultation and an addendum', function () {
    $logFile = tempnam(sys_get_temp_dir(), 'hms-workflow-');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $logFile]);
    Log::forgetChannel('single');

    try {
        $this->travelTo(CarbonImmutable::parse(F::NOW, 'UTC'));
        $branch = F::branch();
        $admin = F::user('admin', $branch);
        $doctor = F::user('doctor', $branch);
        $reception = F::user('receptionist', $branch);
        $nurse = F::user('nurse', $branch);
        $identity = ['full_name' => 'Synthetic Workflow Patient', 'sex' => 'female', 'dob' => '1985-04-12', 'mobile' => '9000014321'];
        $bookingNote = 'Synthetic booking note for privacy check';
        $clinicalNote = 'Synthetic clinical note for privacy check';
        $addendum = 'Synthetic addendum for privacy check';

        $this->actingAs($admin)->post('/admin/doctor-schedules', [
            'doctor_id' => $doctor->id,
            'weekday' => F::WEEKDAY,
            'start_time' => '01:00',
            'end_time' => '02:00',
            'slot_minutes' => 15,
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.doctor-schedules.index'));

        $registration = $this->actingAs($reception)->post('/patients', $identity)->assertSessionHas('status', 'Patient registered.');
        $patient = Patient::query()->sole();
        $selected = "/patients/{$patient->id}";
        $registration->assertRedirect($selected);
        $this->get($selected)->assertInertia(fn (Assert $page) => $page
            ->component('hms/reception/PatientSearch')->where('patient.uhid', $patient->uhid));
        $this->post('/patients/search', ['query' => $patient->uhid])->assertInertia(fn (Assert $page) => $page
            ->where('results.0.id', (string) $patient->id)
            ->where('results.0.mobile_masked', MobileNumber::mask($identity['mobile'])));
        $this->post('/patients/check-duplicate', $identity)->assertInertia(fn (Assert $page) => $page
            ->where('duplicate_match.patient.id', (string) $patient->id)
            ->where('duplicate_match.matched_on', ['name', 'dob', 'sex']));

        $approximate = ['dob' => '', 'approx_age_years' => '41'] + $identity;
        $this->from($selected)->post('/patients', $approximate)
            ->assertRedirect($selected)->assertSessionHasErrors('full_name');
        $this->get($selected)->assertInertia(fn (Assert $page) => $page
            ->where('duplicate_match.tier', 'possible')
            ->where('duplicate_match.source', 'registration')
            ->where('prefill.approx_age_years', '41'));
        $this->assertDatabaseCount('patients', 1);

        $this->get("/appointments/create?patient_id={$patient->id}")->assertInertia(fn (Assert $page) => $page
            ->component('hms/reception/BookAppointment')->where('patient.id', $patient->id));
        $slots = $this->getJson('/appointments/slots?doctor_id='.$doctor->id.'&date='.F::DAY)->assertOk();
        $this->post('/appointments', [
            'patient_id' => $patient->id, 'doctor_id' => $doctor->id,
            'slot_start' => $slots->json('slots.0.start'), 'visit_type' => 'new', 'notes' => $bookingNote,
        ])->assertSessionHasNoErrors()->assertRedirect(route('appointments.index', ['date' => F::DAY, 'doctor_id' => $doctor->id]));
        $appointment = Appointment::query()->sole();

        // 00:30 on the hospital's day, while the database clock is still on yesterday's UTC date.
        $this->travelTo(CarbonImmutable::parse(F::at('00:30')));
        $this->from('/opd/desk')->post("/appointments/{$appointment->id}/check-in")
            ->assertRedirect('/opd/desk')->assertSessionHas('success', 'Checked in. Token T-01.');
        $encounter = Encounter::query()->where('appointment_id', $appointment->id)->sole();
        expect($encounter->token_date->toDateString())->toBe(F::DAY);

        $walkIn = F::patient($branch);
        $this->get("/opd/walk-in?patient_id={$walkIn->id}")->assertInertia(fn (Assert $page) => $page
            ->component('hms/reception/WalkIn')->where('patient.id', $walkIn->id)->where('doctors.0.id', (string) $doctor->id));
        $this->from('/opd/walk-in')->post('/opd/walk-ins', ['patient_id' => $walkIn->id, 'doctor_id' => $doctor->id])
            ->assertRedirect('/opd/desk')->assertSessionHas('success', 'Checked in. Token T-02.');

        $this->actingAs($nurse)->get('/vitals/queue')->assertInertia(fn (Assert $page) => $page
            ->component('hms/nurse/VitalsQueue')->has('queue', 2));
        $vitals = ['systolic' => 120, 'diastolic' => 80, 'temperature_c' => 36.8, 'weight_kg' => 0.3];
        $vital = $this->postJson("/encounters/{$encounter->id}/vitals", $vitals + ['pulse' => 72])
            ->assertCreated()->json('vital.id');
        $this->putJson("/vitals/{$vital}", $vitals + ['pulse' => 74])->assertOk()->assertJsonPath('vital.id', $vital);
        $this->travel(16)->minutes();
        $replacement = $this->putJson("/vitals/{$vital}", $vitals + ['pulse' => 76])->assertOk()->json('vital.id');
        expect($replacement)->not->toBe($vital)
            ->and(Vital::query()->findOrFail($vital)->superseded_by_id)->toBe((int) $replacement);

        $queue = $this->actingAs($doctor)->get('/opd/queue')->assertInertia(fn (Assert $page) => $page
            ->component('hms/doctor/Queue')
            ->has('queue', 2)
            ->where('endpoints.open', '/opd/encounters/{encounter}/consultation/open'))->viewData('page');
        $open = str_replace('{encounter}', (string) $encounter->id, $queue['props']['endpoints']['open']);
        $opening = $this->post($open);
        $consultation = Consultation::query()->sole();
        $chart = "/consultations/{$consultation->id}";
        $opening->assertRedirect($chart);
        $draft = $this->get($chart)->assertInertia(fn (Assert $page) => $page
            ->component('hms/doctor/Consultation')
            ->where('endpoints.queue', '/opd/queue')
            ->where('vitals.0.pulse', 76)
            ->where('note.status', 'draft'))->viewData('page');
        $version = $this->putJson("{$chart}/draft", [
            'version' => $draft['props']['note']['version'],
            'chief_complaint' => 'Synthetic complaint',
            'clinical_notes' => $clinicalNote,
            'diagnosis' => 'Synthetic diagnosis',
        ])->assertOk()->json('version');
        $this->post("{$chart}/sign", ['version' => $version, 'diagnosis' => 'Synthetic diagnosis'])->assertRedirect($chart);
        $this->post("{$chart}/addenda", ['text' => $addendum])->assertRedirect($chart);
        $this->get($chart)->assertInertia(fn (Assert $page) => $page
            ->where('note.status', 'signed')->where('note.addenda.0.text', $addendum));
        expect($encounter->fresh()->status)->toBe(EncounterStatus::Completed);

        $this->artisan('audit:verify')->assertSuccessful();
        $audit = AuditLog::query()->get();
        expect($audit->pluck('action')->all())->toContain(
            'doctor_schedule.created', 'patient.created', 'appointment.created', 'opd.checked_in',
            'vitals.recorded', 'vitals.corrected', 'patient.chart_opened', 'consultation.draft_saved',
            'consultation.signed', 'consultation.addendum_added',
        );
        $auditJson = $audit->toJson();
        $applicationLog = file_get_contents($logFile);
        foreach ([$patient->name, $patient->mobile, $walkIn->name, $walkIn->mobile, $bookingNote, $clinicalNote, $addendum] as $privateValue) {
            expect($auditJson)->not->toContain($privateValue)
                ->and($applicationLog)->not->toContain($privateValue);
        }
    } finally {
        Log::forgetChannel('single');
        unlink($logFile);
    }
});

it('restricts patient prefill to the staff member’s branches and walk-in entry to reception', function () {
    $branch = F::branch();
    $reception = F::user('receptionist', $branch);
    $nurse = F::user('nurse', $branch);
    $outside = F::patient(F::branch('BR2'));

    $this->actingAs($nurse)->get('/opd/walk-in')->assertForbidden();
    $this->get('/opd/desk')->assertInertia(fn (Assert $page) => $page
        ->where('can.check_in', false)->where('can.manage_queue', false));

    $this->actingAs($reception)->get("/opd/walk-in?patient_id={$outside->id}")
        ->assertInertia(fn (Assert $page) => $page->where('patient', null));
    $this->get("/appointments/create?patient_id={$outside->id}")
        ->assertInertia(fn (Assert $page) => $page->where('patient', null));
});

it('offers and books slots in the selected patient’s branch', function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW, 'UTC'));
    $primary = F::branch();
    $other = F::branch('BR2');
    $reception = F::user('receptionist', $primary);
    $reception->syncBranches([$primary->id, $other->id]);
    $doctor = F::doctor($other);
    $patient = F::patient($other);
    F::schedule($doctor, branch: $other);

    $slots = $this->actingAs($reception)->getJson(route('appointments.slots', [
        'doctor_id' => $doctor->id, 'patient_id' => $patient->id, 'date' => F::DAY,
    ]))->assertOk()->assertJsonPath('slots.0.status', 'free');

    $this->postJson('/appointments', [
        'doctor_id' => $doctor->id, 'patient_id' => $patient->id,
        'slot_start' => $slots->json('slots.0.start'), 'visit_type' => 'new',
    ])->assertCreated();
    expect(Appointment::query()->sole()->branch_id)->toBe($other->id);
});
