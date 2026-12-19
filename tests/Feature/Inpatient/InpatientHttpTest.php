<?php

use App\Models\Admission;
use App\Models\AdmissionEvent;
use App\Models\AuditLog;
use App\Models\Bed;
use App\Models\Patient;
use App\Models\Ward;
use App\Services\Inpatient\AdmissionService;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inpatient\InpatientFixtures;

uses(InpatientFixtures::class);

beforeEach(function () {
    $this->setUpInpatient();
    $this->withoutVite();
    $this->reception = $this->staff('receptionist');
    $this->nurse = $this->staff('nurse');
    $this->doctor = $this->staff('doctor');
});

/* ------------------------------ ward screen ------------------------------ */

it('shows the ward screen to reception, doctor, nurse and admin, with free and occupied beds and admitted patients', function () {
    $free = $this->bed('G-01');
    $taken = $this->bed('G-02');
    $this->bed('G-03', ['is_active' => false]);
    $admission = $this->admitInto($taken);

    foreach (['receptionist', 'doctor', 'nurse', 'admin'] as $role) {
        $this->actingAs($this->staff($role))->get(route('inpatient.ward'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('hms/inpatient/Ward')
                ->where('counts.total', 3)
                ->where('counts.available', 1)
                ->where('counts.occupied', 1)
                ->where('counts.out_of_service', 1)
                ->where('counts.admitted', 1)
                ->where('wards.0.beds.0.state', 'available')
                ->where('wards.0.beds.1.state', 'occupied')
                ->where('wards.0.beds.1.admission_id', $admission->id)
                ->where('wards.0.beds.2.state', 'out_of_service')
                ->where('admissions.0.id', $admission->id)
                ->where('admissions.0.bed_code', 'G-02'));
    }
    expect($free->fresh()->isAvailable())->toBeTrue();
});

it('shows only what each role may do on the ward screen', function () {
    $this->bed();

    $this->actingAs($this->reception)->get(route('inpatient.ward'))
        ->assertInertia(fn (Assert $p) => $p->where('can.admit', true)->where('can.transfer', false)->where('can.discharge', false));
    $this->actingAs($this->nurse)->get(route('inpatient.ward'))
        ->assertInertia(fn (Assert $p) => $p->where('can.admit', false)->where('can.transfer', true)->where('can.discharge', false));
    $this->actingAs($this->doctor)->get(route('inpatient.ward'))
        ->assertInertia(fn (Assert $p) => $p->where('can.admit', true)->where('can.transfer', false)->where('can.discharge', true));
});

it('keeps the ward screen away from lab, pharmacy and billing staff and from guests', function () {
    foreach (['lab_technician', 'pharmacist', 'billing'] as $role) {
        $this->actingAs($this->staff($role))->get(route('inpatient.ward'))->assertForbidden();
    }
    auth()->logout();
    $this->get(route('inpatient.ward'))->assertRedirect(route('login'));
});

it('lists only the beds and admissions of the staff member own branch', function () {
    $other = $this->otherBranch();
    $foreignWard = Ward::factory()->create(['branch_id' => $other->id, 'name' => 'Other Ward']);
    Bed::factory()->create(['branch_id' => $other->id, 'ward_id' => $foreignWard->id, 'code' => 'X-01']);
    $this->bed('G-01');

    $this->actingAs($this->reception)->get(route('inpatient.ward'))
        ->assertInertia(fn (Assert $p) => $p->where('counts.total', 1)->has('wards', 1)->where('wards.0.name', 'General Ward'));
});

/* ------------------------------ admit ------------------------------ */

it('opens the admit form with only free beds and preselects the bed that was clicked', function () {
    $free = $this->bed('G-01');
    $taken = $this->bed('G-02');
    $this->admitInto($taken);
    $this->bed('G-03', ['is_active' => false]);
    $patient = $this->patient();

    $this->actingAs($this->reception)->get(route('inpatient.admissions.create', ['patient_id' => $patient->id, 'bed_id' => $free->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p
            ->component('hms/inpatient/AdmitForm')
            ->where('patient.id', $patient->id)
            ->has('available_beds', 1)
            ->where('available_beds.0.id', $free->id)
            ->where('selected_bed_id', $free->id));

    // A taken bed in the link is simply not preselected.
    $this->actingAs($this->reception)->get(route('inpatient.admissions.create', ['bed_id' => $taken->id]))
        ->assertInertia(fn (Assert $p) => $p->where('selected_bed_id', null)->where('patient', null));
});

it('admits over HTTP, lands on the admission, and a repeated post cannot admit twice', function () {
    $bed = $this->bed();
    $patient = $this->patient();
    $payload = ['patient_id' => $patient->id, 'bed_id' => $bed->id, 'attending_doctor_id' => $this->doctor->id, 'reason' => 'Fever and breathlessness'];

    $first = $this->actingAs($this->reception)->post(route('inpatient.admissions.store'), $payload);
    $admission = Admission::query()->firstOrFail();
    $first->assertRedirect(route('inpatient.admissions.show', $admission))->assertSessionHas('success', 'Patient admitted.');

    $this->actingAs($this->reception)->from('/admissions/create')->post(route('inpatient.admissions.store'), $payload)
        ->assertSessionHasErrors('patient_id');

    expect(Admission::query()->count())->toBe(1)
        ->and($bed->fresh()->occupied_by_admission_id)->toBe($admission->id)
        ->and(AdmissionEvent::query()->count())->toBe(1);
});

it('refuses a bed that someone else took first and shows why next to the bed', function () {
    $bed = $this->bed();
    $this->admitInto($bed);

    $this->actingAs($this->reception)->from('/admissions/create')
        ->post(route('inpatient.admissions.store'), ['patient_id' => $this->patient()->id, 'bed_id' => $bed->id, 'reason' => 'Chest pain'])
        ->assertRedirect('/admissions/create')
        ->assertSessionHasErrors(['bed_id' => 'That bed was just taken by another patient. Choose a different bed.']);

    expect(Admission::query()->count())->toBe(1);
});

it('validates the admit form', function () {
    $this->bed();
    $this->actingAs($this->reception)->post(route('inpatient.admissions.store'), [])
        ->assertSessionHasErrors(['patient_id', 'bed_id', 'reason']);
    $this->actingAs($this->reception)->post(route('inpatient.admissions.store'), ['patient_id' => $this->patient()->id, 'bed_id' => 1, 'reason' => 'abc'])
        ->assertSessionHasErrors('reason');
});

it('refuses another branch patient and another branch bed', function () {
    $other = $this->otherBranch();
    $foreignPatient = Patient::factory()->create(['branch_id' => $other->id]);
    $bed = $this->bed();
    $foreignWard = Ward::factory()->create(['branch_id' => $other->id, 'name' => 'Other Ward']);
    $foreignBed = Bed::factory()->create(['branch_id' => $other->id, 'ward_id' => $foreignWard->id, 'code' => 'X-01']);

    $this->actingAs($this->reception)->post(route('inpatient.admissions.store'), ['patient_id' => $foreignPatient->id, 'bed_id' => $bed->id, 'reason' => 'Chest pain'])
        ->assertSessionHasErrors('patient_id');
    $this->actingAs($this->reception)->post(route('inpatient.admissions.store'), ['patient_id' => $this->patient()->id, 'bed_id' => $foreignBed->id, 'reason' => 'Chest pain'])
        ->assertSessionHasErrors('bed_id');

    expect(Admission::query()->count())->toBe(0);
});

/* ---------------------- permissions enforced on the server ---------------------- */

it('enforces each action permission on the server for every role', function () {
    $bed = $this->bed('G-01');
    $spare = $this->bed('G-02');
    $admission = $this->admitInto($bed);
    $transfer = ['bed_id' => $spare->id, 'reason' => 'Needs monitoring'];
    $discharge = ['note' => 'Recovered well'];

    // Reception admits but cannot transfer or discharge.
    $this->actingAs($this->reception)->post(route('inpatient.admissions.transfer', $admission), $transfer)->assertForbidden();
    $this->actingAs($this->reception)->post(route('inpatient.admissions.discharge', $admission), $discharge)->assertForbidden();
    // Nurse transfers but cannot admit or discharge.
    $this->actingAs($this->nurse)->post(route('inpatient.admissions.store'), ['patient_id' => $this->patient()->id, 'bed_id' => $spare->id, 'reason' => 'Chest pain'])->assertForbidden();
    $this->actingAs($this->nurse)->post(route('inpatient.admissions.discharge', $admission), $discharge)->assertForbidden();
    // Doctor admits and discharges but cannot transfer.
    $this->actingAs($this->doctor)->post(route('inpatient.admissions.transfer', $admission), $transfer)->assertForbidden();
    // Admin only looks; lab, pharmacy and billing cannot even look.
    $admin = $this->staff('admin');
    $this->actingAs($admin)->get(route('inpatient.admissions.show', $admission))->assertOk();
    $this->actingAs($admin)->post(route('inpatient.admissions.transfer', $admission), $transfer)->assertForbidden();
    $this->actingAs($admin)->post(route('inpatient.admissions.store'), ['patient_id' => $this->patient()->id, 'bed_id' => $spare->id, 'reason' => 'Chest pain'])->assertForbidden();
    foreach (['lab_technician', 'pharmacist', 'billing'] as $role) {
        $this->actingAs($this->staff($role))->get(route('inpatient.admissions.show', $admission))->assertForbidden();
        $this->actingAs($this->staff($role))->get(route('inpatient.admissions.create'))->assertForbidden();
    }

    expect($admission->fresh()->isAdmitted())->toBeTrue()
        ->and($bed->fresh()->occupied_by_admission_id)->toBe($admission->id)
        ->and($spare->fresh()->isAvailable())->toBeTrue();
});

it('treats an admission of another branch as not found', function () {
    $other = $this->otherBranch();
    $foreignWard = Ward::factory()->create(['branch_id' => $other->id, 'name' => 'Other Ward']);
    $foreignBed = Bed::factory()->create(['branch_id' => $other->id, 'ward_id' => $foreignWard->id, 'code' => 'X-01']);
    $foreignPatient = Patient::factory()->create(['branch_id' => $other->id]);
    $foreignAdmission = app(AdmissionService::class)
        ->admit($foreignPatient, $foreignBed->id, $this->staff('receptionist', $other), null, 'Chest pain');
    $spare = $this->bed();

    $this->actingAs($this->nurse)->get(route('inpatient.admissions.show', $foreignAdmission))->assertNotFound();
    $this->actingAs($this->nurse)->post(route('inpatient.admissions.transfer', $foreignAdmission), ['bed_id' => $spare->id, 'reason' => 'Needs monitoring'])->assertNotFound();
    $this->actingAs($this->doctor)->post(route('inpatient.admissions.discharge', $foreignAdmission), ['note' => 'Recovered well'])->assertNotFound();
    expect($foreignAdmission->fresh()->isAdmitted())->toBeTrue();
});

/* ------------------------------ transfer and discharge ------------------------------ */

it('moves a patient and frees the old bed only after the move works, then discharges', function () {
    $old = $this->bed('G-01');
    $new = $this->bed('G-02');
    $admission = $this->admitInto($old);

    // A refused move (target taken) leaves the patient in the old bed.
    $this->admitInto($taken = $this->bed('G-03'));
    $this->actingAs($this->nurse)->from('/x')->post(route('inpatient.admissions.transfer', $admission), ['bed_id' => $taken->id, 'reason' => 'Needs monitoring'])
        ->assertSessionHasErrors('bed_id');
    expect($old->fresh()->occupied_by_admission_id)->toBe($admission->id);

    $this->actingAs($this->nurse)->from('/x')->post(route('inpatient.admissions.transfer', $admission), ['bed_id' => $new->id, 'reason' => 'Needs monitoring'])
        ->assertRedirect('/x')->assertSessionHas('success');
    expect($old->fresh()->isAvailable())->toBeTrue()
        ->and($new->fresh()->occupied_by_admission_id)->toBe($admission->id);

    $this->actingAs($this->doctor)->from('/x')->post(route('inpatient.admissions.discharge', $admission), ['note' => 'Recovered well'])
        ->assertRedirect('/x')->assertSessionHas('success');
    expect($new->fresh()->isAvailable())->toBeTrue()
        ->and($admission->fresh()->isAdmitted())->toBeFalse();

    // Nothing more can be done to a discharged admission.
    $this->actingAs($this->doctor)->from('/x')->post(route('inpatient.admissions.discharge', $admission), ['note' => 'Recovered well'])
        ->assertSessionHasErrors('note');
    $this->actingAs($this->nurse)->from('/x')->post(route('inpatient.admissions.transfer', $admission), ['bed_id' => $old->id, 'reason' => 'Needs monitoring'])
        ->assertSessionHasErrors('bed_id');
    expect(AdmissionEvent::query()->where('admission_id', $admission->id)->count())->toBe(3);
});

it('shows the admission with its history and only the actions the role may take', function () {
    $old = $this->bed('G-01');
    $admission = $this->admitInto($old);
    $new = $this->bed('G-02');
    $this->actingAs($this->nurse)->post(route('inpatient.admissions.transfer', $admission), ['bed_id' => $new->id, 'reason' => 'Needs monitoring']);

    $this->actingAs($this->nurse)->get(route('inpatient.admissions.show', $admission))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p
            ->component('hms/inpatient/AdmissionShow')
            ->where('admission.bed_code', 'G-02')
            ->has('events', 2)
            ->where('events.1.type', 'transferred')
            ->where('events.1.from_bed', 'General Ward / G-01')
            ->where('events.1.to_bed', 'General Ward / G-02')
            ->where('can.transfer', true)->where('can.discharge', false));
    $this->actingAs($this->doctor)->get(route('inpatient.admissions.show', $admission))
        ->assertInertia(fn (Assert $p) => $p->where('can.transfer', false)->where('can.discharge', true)->has('available_beds', 0));
});

it('validates the transfer and discharge forms', function () {
    $admission = $this->admitInto($this->bed());
    $this->actingAs($this->nurse)->post(route('inpatient.admissions.transfer', $admission), [])->assertSessionHasErrors(['bed_id', 'reason']);
    $this->actingAs($this->doctor)->post(route('inpatient.admissions.discharge', $admission), [])->assertSessionHasErrors('note');
});

/* ------------------------------ audit trail ------------------------------ */

it('audits who viewed, admitted, moved and discharged, without patient details', function () {
    $patient = $this->patient();
    $old = $this->bed('G-01');
    $new = $this->bed('G-02');

    $this->actingAs($this->reception)->post(route('inpatient.admissions.store'), ['patient_id' => $patient->id, 'bed_id' => $old->id, 'reason' => 'Fever and breathlessness']);
    $admission = Admission::query()->firstOrFail();
    $this->actingAs($this->nurse)->get(route('inpatient.ward'));
    $this->actingAs($this->nurse)->get(route('inpatient.admissions.show', $admission));
    $this->actingAs($this->nurse)->post(route('inpatient.admissions.transfer', $admission), ['bed_id' => $new->id, 'reason' => 'Needs monitoring']);
    $this->actingAs($this->doctor)->post(route('inpatient.admissions.discharge', $admission), ['note' => 'Recovered well']);

    $actions = AuditLog::query()->pluck('action')->all();
    expect($actions)->toContain('inpatient.admitted', 'inpatient.transferred', 'inpatient.discharged', 'inpatient.ward.viewed', 'inpatient.admission.viewed');

    $byUser = fn (string $action) => AuditLog::query()->where('action', $action)->value('user_id');
    expect($byUser('inpatient.admitted'))->toBe($this->reception->id)
        ->and($byUser('inpatient.transferred'))->toBe($this->nurse->id)
        ->and($byUser('inpatient.discharged'))->toBe($this->doctor->id);

    $json = AuditLog::query()->get()->map(fn ($row) => json_encode($row->getAttributes()))->implode("\n");
    expect($json)->not->toContain($patient->name)->not->toContain((string) $patient->mobile);
});
