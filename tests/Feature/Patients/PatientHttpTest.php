<?php

require_once __DIR__.'/PatientTestHelpers.php';

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\Vital;
use App\Services\Patients\DuplicateDecision;
use App\Services\Patients\PatientAge;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->reception = staff('receptionist');
});

/*
| Permission matrix: expected status per role and route. 200/201 = allowed,
| 403 = can: middleware, 302 = guest redirect. Branch isolation is separate.
*/
dataset('roles', ['receptionist', 'doctor', 'nurse', 'lab_technician', 'pharmacist', 'billing', 'admin']);

it('enforces the permission matrix on every patients route', function (string $role) {
    $user = staff($role);
    $patient = registerAs($this->reception);
    $survivor = registerAs($this->reception, ['name' => 'Anita Desai', 'gender' => 'female', 'dob' => '1990-01-01']);

    $can = fn (string $permission) => $user->hasPermission($permission);
    $this->actingAs($user);

    $this->getJson('/patients/search?q=ramesh')->assertStatus($can('patients.view') ? 200 : 403);
    $this->get('/patients/search')->assertStatus($can('patients.view') ? 200 : 403);
    $this->getJson("/patients/{$patient->id}")->assertStatus($can('patients.view') ? 200 : 403);
    $this->postJson('/patients', patientData(['name' => 'Kavya Nair', 'gender' => 'female']))
        ->assertStatus($can('patients.create') ? 201 : 403);
    $this->putJson("/patients/{$patient->id}", ['guardian_name' => 'Kamala Sharma'])
        ->assertStatus($can('patients.edit') ? 200 : 403);
    $this->postJson("/patients/{$survivor->id}/merge", ['survivor_id' => $patient->id, 'reason' => 'Same person registered twice'])
        ->assertStatus($can('patients.merge') ? 200 : 403);
})->with('roles');

it('matches the brief: reception registers, doctor/nurse view only, admin merges, billing cannot register', function () {
    expect(staff('receptionist')->hasPermission('patients.create'))->toBeTrue()
        ->and(staff('doctor')->hasPermission('patients.view'))->toBeTrue()
        ->and(staff('doctor')->hasPermission('patients.create'))->toBeFalse()
        ->and(staff('nurse')->hasPermission('patients.view'))->toBeTrue()
        ->and(staff('nurse')->hasPermission('patients.create'))->toBeFalse()
        ->and(staff('admin')->hasPermission('patients.merge'))->toBeTrue()
        ->and(staff('billing')->hasPermission('patients.create'))->toBeFalse();

    $this->actingAs(staff('billing'))->postJson('/patients', patientData())->assertForbidden();
    $this->actingAs(staff('doctor'))->postJson('/patients', patientData())->assertForbidden();
    expect(Patient::query()->count())->toBe(0);
});

it('redirects guests to login', function () {
    $this->get('/patients/search')->assertRedirect('/login');
    $this->post('/patients', patientData())->assertRedirect('/login');
});

it('returns the picker JSON contract with masked mobiles', function () {
    $p = registerAs($this->reception, ['mobile' => '9876540142']);

    $this->actingAs(staff('doctor'))->getJson('/patients/search?q=ramesh')
        ->assertOk()
        ->assertExactJson([
            'data' => [[
                'id' => $p->id,
                'uhid' => $p->uhid,
                'name' => 'Ramesh Sharma',
                'gender' => 'male',
                'age' => PatientAge::fromDob('1985-04-12'),
                'age_label' => PatientAge::fromDob('1985-04-12').' y',
                'dob' => '1985-04-12',
                'mobile_masked' => '98XXXX0142',
            ]],
            'meta' => ['query_type' => 'name', 'count' => 1, 'limit' => 20],
        ]);
});

it('never returns a full mobile from search', function () {
    registerAs($this->reception, ['mobile' => '9876540142']);

    $this->actingAs($this->reception)->getJson('/patients/search?q=9876540142')->assertOk()->assertDontSee('9876540142');
    $this->actingAs($this->reception)->postJson('/patients/search', ['query' => 'ramesh'])->assertOk()->assertDontSee('9876540142');
});

it('shows the full mobile on the detail view only to roles that can edit', function () {
    $p = registerAs($this->reception, ['mobile' => '9876540142']);

    $this->actingAs($this->reception)->getJson("/patients/{$p->id}")
        ->assertOk()->assertJsonPath('patient.mobile', '9876540142')->assertJsonPath('patient.can_edit', true);

    foreach (['doctor', 'nurse', 'lab_technician', 'admin'] as $role) {
        $this->actingAs(staff($role))->getJson("/patients/{$p->id}")
            ->assertOk()
            ->assertJsonPath('patient.mobile', null)
            ->assertJsonPath('patient.mobile_masked', '98XXXX0142')
            ->assertDontSee('9876540142');
    }
});

it('audits a detail view as patient.viewed with IDs only', function () {
    $p = registerAs($this->reception);
    $doctor = staff('doctor');

    $this->actingAs($doctor)->get("/patients/{$p->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('hms/reception/PatientSearch')->where('patient.id', (string) $p->id));

    $log = AuditLog::query()->where('action', 'patient.viewed')->sole();
    expect($log->entity_id)->toBe((string) $p->id)->and($log->user_id)->toBe($doctor->id);
});

it('isolates branches: another branch\'s patient is a 404 on every route', function () {
    $br2 = patientBranch('BR2');
    $far = registerAs(staff('receptionist', $br2));
    $admin = staff('admin');
    $near = registerAs($this->reception, ['name' => 'Anita Desai', 'gender' => 'female']);

    $this->actingAs($this->reception)->getJson("/patients/{$far->id}")->assertNotFound();
    $this->actingAs($this->reception)->putJson("/patients/{$far->id}", ['guardian_name' => 'X Y'])->assertNotFound();
    $this->actingAs($this->reception)->postJson('/patients/select', ['patient_id' => $far->id])->assertNotFound();
    $this->actingAs($admin)->postJson("/patients/{$far->id}/merge", ['survivor_id' => $near->id, 'reason' => 'Same person twice'])->assertNotFound();
    $this->actingAs($admin)->postJson("/patients/{$near->id}/merge", ['survivor_id' => $far->id, 'reason' => 'Same person twice'])->assertNotFound();
    expect(AuditLog::query()->where('action', 'patient.viewed')->count())->toBe(0);
});

it('returns 409 with match summaries when a duplicate decision is needed', function () {
    $existing = registerAs($this->reception, ['mobile' => '9876540142']);

    $this->actingAs($this->reception)->postJson('/patients', patientData(['name' => 'ramesh  sharma', 'mobile' => '9000099999']))
        ->assertStatus(409)
        ->assertJsonPath('code', 'duplicate_patient')
        ->assertJsonPath('tier', 'hard')
        ->assertJsonPath('matches.0.id', (string) $existing->id)
        ->assertJsonPath('matches.0.uhid', $existing->uhid)
        ->assertJsonPath('matches.0.mobile_masked', '98XXXX0142')
        ->assertJsonPath('matches.0.matched_on', ['name', 'dob', 'sex'])
        ->assertDontSee('9876540142');

    expect(Patient::query()->count())->toBe(1);
});

it('accepts an override or use_existing decision over HTTP', function () {
    $existing = registerAs($this->reception);
    $this->actingAs($this->reception);

    $this->postJson('/patients', patientData(['duplicate_override_reason' => 'short']))
        ->assertStatus(422)->assertJsonValidationErrors('duplicate_override_reason');

    $this->postJson('/patients', patientData(['duplicate_decision' => 'use_existing', 'duplicate_of_patient_id' => $existing->id]))
        ->assertOk()->assertJsonPath('created', false)->assertJsonPath('patient.id', $existing->id);

    $this->postJson('/patients', patientData([
        'duplicate_override_reason' => 'Twins: verified with ID cards',
        'duplicate_of_patient_id' => $existing->id,
    ]))->assertCreated()->assertJsonPath('created', true);

    expect(Patient::query()->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'patient.duplicate_override')->sole()->reason)->toBe('Twins: verified with ID cards');
});

it('accepts the reception page payload and redirects to the patient', function () {
    $response = $this->actingAs($this->reception)->post('/patients', [
        'full_name' => 'Diya Menon', 'sex' => 'female', 'dob' => '', 'approx_age_years' => '30',
        'mobile' => '9000066666', 'guardian_name' => '', 'guardian_relation' => '', 'id_type' => 'abha', 'id_number' => '12-3456-7890-1234',
    ]);

    $patient = Patient::query()->sole();
    $response->assertRedirect(route('patients.show', $patient));
    expect($patient->age_years_approx)->toBe(30)->and($patient->dob)->toBeNull()->and($patient->abha_id)->toBe('12-3456-7890-1234');
});

it('reports reception page errors under the page\'s field names', function () {
    $this->actingAs($this->reception)->from('/patients/search')
        ->post('/patients', ['full_name' => '', 'sex' => '', 'dob' => '', 'approx_age_years' => '', 'mobile' => '123'])
        ->assertRedirect('/patients/search')
        ->assertSessionHasErrors(['full_name', 'sex', 'dob', 'mobile']);

    $this->actingAs($this->reception)->from('/patients/search')
        ->post('/patients', ['full_name' => 'Baby Rohan', 'sex' => 'male', 'dob' => now()->subYears(2)->format('Y-m-d'), 'mobile' => '9000012345'])
        ->assertSessionHasErrors(['guardian_name', 'guardian_relation']);
});

it('bounces a duplicate from the reception page back with duplicate_match', function () {
    $existing = registerAs($this->reception);

    $this->actingAs($this->reception)->from('/patients/search')
        ->post('/patients', ['full_name' => 'Ramesh Sharma', 'sex' => 'male', 'dob' => '1985-04-12', 'mobile' => '9000099999'])
        ->assertRedirect('/patients/search')
        ->assertSessionHasErrors('full_name')
        ->assertSessionHas('patients.duplicate_match.patient.id', (string) $existing->id);

    $this->get('/patients/search')->assertInertia(fn (Assert $page) => $page
        ->component('hms/reception/PatientSearch')
        ->where('duplicate_match.patient.uhid', $existing->uhid)
        ->where('duplicate_match.matched_on', ['name', 'dob', 'sex']));
});

it('serves the live duplicate check and the POST search as page responses', function () {
    $existing = registerAs($this->reception);
    $this->actingAs($this->reception);

    $this->post('/patients/check-duplicate', ['full_name' => 'RAMESH SHARMA', 'sex' => 'male', 'dob' => '1985-04-12'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('duplicate_match.patient.id', (string) $existing->id));

    // Same mobile but different name/DOB: the live check never matches on mobile.
    $this->post('/patients/check-duplicate', ['full_name' => 'Kavya Nair', 'sex' => 'female', 'dob' => '1985-04-12'])
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('duplicate_match', null));

    $this->post('/patients/search', ['query' => 'ramesh'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('searched', true)->has('results', 1)
            ->where('results.0.mobile_masked', '90XXXX2345')
            ->where('endpoints.search', route('patients.search.submit')));
});

it('select redirects to the patient, following merges', function () {
    $survivor = registerAs($this->reception);
    $loser = registerAs($this->reception, ['name' => 'Anita Desai', 'gender' => 'female']);
    $loser->forceFill(['merged_into_id' => $survivor->id])->save();

    $this->actingAs($this->reception)->post('/patients/select', ['patient_id' => $loser->id])
        ->assertRedirect(route('patients.show', $survivor));
    $this->get(route('patients.show', $loser))->assertRedirect(route('patients.show', $survivor));
});

it('updates with changed field names audited and re-checks duplicates', function () {
    $a = registerAs($this->reception);
    $b = registerAs($this->reception, ['name' => 'Anita Desai', 'gender' => 'female', 'dob' => '1990-01-01']);
    $this->actingAs($this->reception);

    $this->putJson("/patients/{$a->id}", ['mobile' => '+91 90000 77777', 'name' => 'Ramesh Sharma'])
        ->assertOk()->assertJsonPath('patient.mobile', '9000077777');
    expect(AuditLog::query()->where('action', 'patient.updated')->sole()->metadata)->toBe(['fields' => ['mobile']]);

    $this->putJson("/patients/{$b->id}", ['name' => 'Ramesh Sharma', 'gender' => 'male', 'dob' => '1985-04-12'])
        ->assertStatus(409)->assertJsonPath('matches.0.id', (string) $a->id);
    expect($b->fresh()->name)->toBe('Anita Desai');

    $this->putJson("/patients/{$b->id}", ['mobile' => '12345'])->assertStatus(422)->assertJsonValidationErrors('mobile');
    expect(auditText())->not->toContain('9000077777')->not->toContain('Anita');
});

it('merges a duplicate into the survivor, moving appointments, encounters and vitals', function () {
    $survivor = registerAs($this->reception);
    $loser = registerAs($this->reception, ['mobile' => '9000055555'], DuplicateDecision::override('Registered again by mistake', $survivor->id));
    $branch = ['branch_id' => $survivor->branch_id];

    $appointment = Appointment::factory()->create([...$branch, 'patient_id' => $loser->id]);
    $encounter = Encounter::factory()->create([...$branch, 'patient_id' => $loser->id]);
    $vital = Vital::factory()->create([...$branch, 'encounter_id' => $encounter->id, 'patient_id' => $loser->id]);
    $kept = Appointment::factory()->create([...$branch, 'patient_id' => $survivor->id]);

    $admin = staff('admin');
    $this->actingAs($admin)->postJson("/patients/{$loser->id}/merge", ['survivor_id' => $survivor->id, 'reason' => 'short'])
        ->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->actingAs($admin)->postJson("/patients/{$loser->id}/merge", ['survivor_id' => $loser->id, 'reason' => 'Same person registered twice'])
        ->assertStatus(422);

    $this->actingAs($admin)->postJson("/patients/{$loser->id}/merge", ['survivor_id' => $survivor->id, 'reason' => 'Same person registered twice'])
        ->assertOk()->assertJsonPath('survivor.id', $survivor->id)->assertJsonPath('merged_patient_id', $loser->id);

    expect($appointment->fresh()->patient_id)->toBe($survivor->id)
        ->and($encounter->fresh()->patient_id)->toBe($survivor->id)
        ->and($vital->fresh()->patient_id)->toBe($survivor->id)
        ->and($kept->fresh()->patient_id)->toBe($survivor->id)
        ->and($loser->fresh()->merged_into_id)->toBe($survivor->id)
        ->and($loser->fresh()->dedup_key)->toBeNull();

    $log = AuditLog::query()->where('action', 'patient.merged')->sole();
    expect($log->entity_id)->toBe((string) $loser->id)
        ->and($log->reason)->toBe('Same person registered twice')
        ->and($log->metadata)->toEqual(['survivor_id' => $survivor->id, 'appointments_moved' => 1, 'encounters_moved' => 1, 'vitals_moved' => 1]);

    // Merging an already-merged record is refused; editing it too.
    $this->actingAs($admin)->postJson("/patients/{$loser->id}/merge", ['survivor_id' => $survivor->id, 'reason' => 'Same person registered twice'])
        ->assertStatus(422);
    $this->actingAs($this->reception)->putJson("/patients/{$loser->id}", ['guardian_name' => 'Someone Else'])->assertStatus(422);
});

it('keeps patient data out of every audit row across a full workflow', function () {
    $this->actingAs($this->reception);
    $this->postJson('/patients', patientData(['mobile' => '9876540142']))->assertCreated();
    $id = Patient::query()->value('id');
    $this->postJson('/patients', patientData(['mobile' => '9876540142']))->assertStatus(409);
    $this->getJson('/patients/search?q=ramesh')->assertOk();
    $this->getJson('/patients/search?q=9876540142')->assertOk();
    $this->getJson("/patients/{$id}")->assertOk();
    $this->putJson("/patients/{$id}", ['guardian_name' => 'Kamala Devi', 'guardian_relation' => 'Mother'])->assertOk();

    $text = auditText();
    foreach (['amesh', 'harma', 'Kamala', 'Mother', '9876540142', '0142', '1985-04-12'] as $needle) {
        expect($text)->not->toContain($needle);
    }
    expect(AuditLog::query()->pluck('action')->unique()->values()->all())
        ->toContain('patient.created', 'patient.searched', 'patient.viewed', 'patient.updated');
});
