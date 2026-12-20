<?php

use App\Enums\AppointmentStatus;
use App\Enums\PatientLinkStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientAccount;
use App\Models\PatientAccountLink;
use App\Models\Prescription;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\PatientPortal\PortalFixtures;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

uses(PortalFixtures::class);

beforeEach(fn () => $this->setUpPortal());

/** An existing desk patient with some history the portal must not show to a look-alike. */
function patientWithHistory(string $name, string $dob, string $gender, string $mobile): Patient
{
    $patient = test()->deskPatient($name, $dob, $gender, $mobile);
    Appointment::factory()->create([
        'branch_id' => test()->branch->id, 'patient_id' => $patient->id, 'doctor_id' => test()->doctor->id,
        'slot_start' => F::at('09:45'), 'slot_end' => F::at('10:00'), 'status' => AppointmentStatus::Booked,
    ]);
    Prescription::factory()->create(['branch_id' => test()->branch->id, 'patient_id' => $patient->id]);

    return $patient;
}

it('sends a sign-up that matches an existing record to Reception, and shows no history', function () {
    $existing = patientWithHistory('Meena Pillai', '1975-03-02', 'female', '9812300111');

    $account = $this->signUp('9812300222', 'Meena Pillai', '1975-03-02');

    $link = PatientAccountLink::acrossBranches()->sole();
    expect($link->status)->toBe(PatientLinkStatus::Pending)
        ->and($link->patient_id)->toBeNull()
        ->and($link->candidate_patient_ids)->toBe([$existing->id])
        ->and(Patient::acrossBranches()->where('registered_via', 'patient_portal')->count())->toBe(0); // no new record

    $this->get('/patient')->assertInertia(fn (Assert $page) => $page
        ->where('links.0.status', 'pending')
        ->where('links.0.uhid', null)
        ->where('next_appointment', null)
        ->where('counts.upcoming', 0)
        ->where('counts.documents', 0));
    $this->get('/patient/appointments')->assertInertia(fn (Assert $page) => $page->where('upcoming', [])->where('past', []));
    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page->where('prescriptions', []));

    // Booking waits for Reception.
    $this->get('/patient/book')->assertInertia(fn (Assert $page) => $page->where('notice', fn ($n) => str_contains((string) $n, 'Reception is confirming your details')));
    $this->post('/patient/book', ['doctor_id' => $this->doctor->id, 'branch_id' => $this->branch->id, 'slot_start' => F::at('09:00')]);
    expect(Appointment::acrossBranches()->whereNotNull('patient_account_id')->count())->toBe(0);

    $audit = AuditLog::query()->where('action', 'patient_portal.sent_to_reception')->sole();
    expect($audit->user_id)->toBeNull()->and($audit->metadata['patient_account_id'])->toBe($account->id);
});

it('never links on a shared mobile number alone: a different name gets a new record', function () {
    $mother = patientWithHistory('Lakshmi Rao', '1968-11-20', 'female', '9845000333');

    $this->signUp('9845000333', 'Arjun Rao', '1999-01-15', 'male');

    $link = PatientAccountLink::acrossBranches()->sole();
    expect($link->status)->toBe(PatientLinkStatus::Active)
        ->and($link->patient_id)->not->toBe($mother->id)
        ->and(Patient::acrossBranches()->find($link->patient_id)->name)->toBe('Arjun Rao');

    $this->get('/patient/appointments')->assertInertia(fn (Assert $page) => $page->where('upcoming', [])->where('past', []));
    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page->where('prescriptions', []));
});

it('sends the same name with the same mobile to Reception even with another date of birth', function () {
    patientWithHistory('Farah Khan', '1980-07-07', 'female', '9700012345');

    $this->signUp('9700012345', 'Farah Khan', '1983-02-02');

    expect(PatientAccountLink::acrossBranches()->sole()->status)->toBe(PatientLinkStatus::Pending)
        ->and(Patient::acrossBranches()->where('registered_via', 'patient_portal')->count())->toBe(0);
});

it('lets Reception confirm the match, after which the patient sees that record', function () {
    $existing = patientWithHistory('Meena Pillai', '1975-03-02', 'female', '9812300111');
    $account = $this->signUp('9812300222', 'Meena Pillai', '1975-03-02');
    $link = PatientAccountLink::acrossBranches()->sole();

    $this->actingAs($this->reception)->get('/reception/online-sign-ups')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('hms/reception/OnlineSignups')->has('signups', 1)->where('signups.0.mobile_masked', '98XXXX0222'));
    $this->actingAs($this->reception)->get("/reception/online-sign-ups/{$link->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('hms/reception/OnlineSignupShow')
            ->where('candidates.0.id', (string) $existing->id)
            ->where('candidates.0.uhid', $existing->uhid)
            ->where('candidates.0.mobile_matches', false));

    $this->actingAs($this->reception)->post("/reception/online-sign-ups/{$link->id}/link", ['patient_id' => $existing->id])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/reception/online-sign-ups');

    $link->refresh();
    expect($link->status)->toBe(PatientLinkStatus::Active)
        ->and($link->patient_id)->toBe($existing->id)
        ->and($link->reviewed_by)->toBe($this->reception->id);

    $approved = AuditLog::query()->where('action', 'patient_portal.link_approved')->sole();
    expect($approved->user_id)->toBe($this->reception->id)
        ->and($approved->metadata['patient_id'])->toBe($existing->id)
        ->and(AuditLog::query()->where('action', 'patient_portal.signup_viewed')->count())->toBe(1);

    // The patient now sees the linked record's appointment and prescription.
    $this->signInAs($account);
    $this->get('/patient')->assertInertia(fn (Assert $page) => $page->where('links.0.status', 'active')->where('links.0.uhid', $existing->uhid)
        ->where('next_appointment.doctor', 'Dr. Kavya Iyer'));
    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page->has('prescriptions', 1));
});

it('lets Reception create a new record for a different person, with a reason', function () {
    $existing = patientWithHistory('Meena Pillai', '1975-03-02', 'female', '9812300111');
    $this->signUp('9812300222', 'Meena Pillai', '1975-03-02');
    $link = PatientAccountLink::acrossBranches()->sole();

    $this->actingAs($this->reception)->post("/reception/online-sign-ups/{$link->id}/new-record", ['reason' => 'short'])
        ->assertSessionHasErrors('reason');
    $this->actingAs($this->reception)->post("/reception/online-sign-ups/{$link->id}/new-record", ['reason' => 'Different person: confirmed by phone'])
        ->assertSessionHasNoErrors();

    $link->refresh();
    $created = Patient::acrossBranches()->findOrFail($link->patient_id);
    expect($link->status)->toBe(PatientLinkStatus::Active)
        ->and($link->outcome)->toBe(PatientAccountLink::OUTCOME_NEW_RECORD_BY_RECEPTION)
        ->and($created->id)->not->toBe($existing->id)
        ->and($created->duplicate_of_patient_id)->toBe($existing->id)
        ->and($created->created_by)->toBe($this->reception->id)
        ->and(AuditLog::query()->where('action', 'patient.duplicate_override')->sole()->user_id)->toBe($this->reception->id);
});

it('lets Reception decline a sign-up it cannot confirm; the patient is told to contact Reception', function () {
    patientWithHistory('Meena Pillai', '1975-03-02', 'female', '9812300111');
    $account = $this->signUp('9812300222', 'Meena Pillai', '1975-03-02');
    $link = PatientAccountLink::acrossBranches()->sole();

    $this->actingAs($this->reception)->post("/reception/online-sign-ups/{$link->id}/reject", ['reason' => 'Could not reach the patient to confirm'])
        ->assertSessionHasNoErrors();

    expect($link->refresh()->status)->toBe(PatientLinkStatus::Rejected)
        ->and($link->patient_id)->toBeNull()
        ->and(AuditLog::query()->where('action', 'patient_portal.link_rejected')->sole()->reason)->toBe('Could not reach the patient to confirm');

    $this->signInAs($account);
    $this->get('/patient')->assertInertia(fn (Assert $page) => $page->where('links.0.status', 'rejected'));
    $this->get('/patient/book')->assertInertia(fn (Assert $page) => $page->where('notice', fn ($n) => str_contains((string) $n, 'could not confirm')));
});

it('only links to one of the listed matches, and never to a record another account already holds', function () {
    $existing = patientWithHistory('Meena Pillai', '1975-03-02', 'female', '9812300111');
    $other = $this->deskPatient('Sunil Das', '1960-01-01', 'male', '9822200999');
    $this->signUp('9812300222', 'Meena Pillai', '1975-03-02');
    $link = PatientAccountLink::acrossBranches()->sole();

    $this->actingAs($this->reception)->post("/reception/online-sign-ups/{$link->id}/link", ['patient_id' => $other->id])
        ->assertSessionHasErrors(['patient_id' => 'Choose one of the records listed for this sign-up.']);

    // Another online account already holds the existing record.
    $holder = PatientAccount::query()->create([
        'mobile' => '9811111111', 'mobile_verified_at' => now(), 'name' => 'Meena Pillai', 'dob' => '1975-03-02', 'gender' => 'female',
    ]);
    PatientAccountLink::query()->create([
        'patient_account_id' => $holder->id, 'branch_id' => $this->branch->id, 'patient_id' => $existing->id,
        'status' => PatientLinkStatus::Active, 'outcome' => PatientAccountLink::OUTCOME_LINKED_EXISTING,
    ]);

    $this->actingAs($this->reception)->post("/reception/online-sign-ups/{$link->id}/link", ['patient_id' => $existing->id])
        ->assertSessionHasErrors('patient_id');
    expect($link->refresh()->status)->toBe(PatientLinkStatus::Pending);
});

it('keeps the sign-up queue to receptionists of the same branch', function () {
    patientWithHistory('Meena Pillai', '1975-03-02', 'female', '9812300111');
    $this->signUp('9812300222', 'Meena Pillai', '1975-03-02');
    $link = PatientAccountLink::acrossBranches()->sole();

    foreach (['doctor', 'nurse', 'billing', 'admin'] as $role) {
        $this->actingAs(F::user($role))->get('/reception/online-sign-ups')->assertForbidden();
    }

    $elsewhere = F::user('receptionist', F::branch('BR2'));
    $this->actingAs($elsewhere)->get("/reception/online-sign-ups/{$link->id}")->assertNotFound();
    $this->actingAs($elsewhere)->post("/reception/online-sign-ups/{$link->id}/reject", ['reason' => 'Could not reach the patient'])->assertNotFound();
    $this->actingAs($elsewhere)->get('/reception/online-sign-ups')->assertInertia(fn (Assert $page) => $page->has('signups', 0));
    expect($link->refresh()->status)->toBe(PatientLinkStatus::Pending);
});
