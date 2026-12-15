<?php

use App\Enums\ConsultationStatus;
use App\Enums\EncounterStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\User;
use App\Models\Vital;
use App\Services\Consultations\ConsultationService;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = clinicWorld();
});

/** Open the doctor's consultation through the service (no HTTP) and return it. */
function startedConsultation(array $attrs = []): Consultation
{
    $w = test()->w;
    $c = app(ConsultationService::class)->open($w['encounter'], $w['doctor']);
    if ($attrs) {
        $c = app(ConsultationService::class)->saveDraft($c, $w['doctor'], $attrs, ConsultationService::version($c));
    }

    return $c;
}

function signedConsultation(): Consultation
{
    $w = test()->w;
    $c = startedConsultation();

    return app(ConsultationService::class)->sign($c, $w['doctor'], ['chief_complaint' => 'Cough', 'diagnosis' => 'Synthetic dx']);
}

/* ------------------------------ open ------------------------------ */

it('opens a consultation for the doctor\'s own encounter and redirects to the page', function () {
    $this->actingAs($this->w['doctor']);

    $response = $this->post("/opd/encounters/{$this->w['encounter']->id}/consultation/open");

    $consultation = Consultation::query()->firstOrFail();
    $response->assertRedirect("/consultations/{$consultation->id}");
    expect($this->w['encounter']->fresh()->status)->toBe(EncounterStatus::InConsult);
});

it('passes an optional reason to the audit trail on open', function () {
    $this->actingAs($this->w['doctor'])
        ->post("/opd/encounters/{$this->w['encounter']->id}/consultation/open", ['reason' => 'Review after lab call']);

    expect(AuditLog::query()->where('action', 'patient.chart_opened')->firstOrFail()->reason)->toBe('Review after lab call');
});

it('refuses open to everyone but the encounter\'s own doctor', function (string $who) {
    $this->actingAs($this->w[$who])
        ->post("/opd/encounters/{$this->w['encounter']->id}/consultation/open")
        ->assertForbidden();

    expect(Consultation::query()->count())->toBe(0)
        ->and($this->w['encounter']->fresh()->status)->toBe(EncounterStatus::Waiting);
})->with(['otherDoctor', 'nurse', 'reception', 'admin', 'billing']);

it('returns 404 when opening an encounter in another branch', function () {
    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    Auth::forgetUser();
    $foreign = Encounter::factory()->create(['branch_id' => $other->id]);

    $this->actingAs($this->w['doctor'])->post("/opd/encounters/{$foreign->id}/consultation/open")->assertNotFound();
});

it('redirects guests to login on every consultation route', function () {
    $c = startedConsultation();

    $this->get("/consultations/{$c->id}")->assertRedirect('/login');
    $this->putJson("/consultations/{$c->id}/draft", [])->assertUnauthorized();
    $this->post("/consultations/{$c->id}/sign")->assertRedirect('/login');
    $this->post("/consultations/{$c->id}/addenda")->assertRedirect('/login');
    $this->post("/opd/encounters/{$this->w['encounter']->id}/consultation/open")->assertRedirect('/login');
});

/* ------------------------------ show ------------------------------ */

it('shows the consultation page to the owning doctor with vitals and who entered them', function () {
    $this->actingAs($this->w['nurse']);
    app(\App\Services\Vitals\VitalsService::class)->record($this->w['encounter'], validVitals(), $this->w['nurse']);
    $c = startedConsultation();

    $this->actingAs($this->w['doctor'])
        ->get("/consultations/{$c->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('hms/doctor/Consultation', false)
            ->where('encounter.id', (string) $this->w['encounter']->id)
            ->where('patient.allergies.state', 'not_assessed')
            ->where('vitals.0.entered_by.name', $this->w['nurse']->name)
            ->where('vitals.0.entered_by.role', 'nurse')
            ->where('vitals.0.systolic', 120)
            ->where('note.status', 'draft')
            ->where('abilities.edit', true)
            ->where('abilities.sign', true)
            ->has('note.version')
            ->where('endpoints.save_draft', "/consultations/{$c->id}/draft")
            ->where('endpoints.sign', "/consultations/{$c->id}/sign")
        );

    expect(AuditLog::query()->where('action', 'consultation.viewed')->count())->toBe(1);
});

it('does not expose patient data in URLs', function () {
    $c = startedConsultation();
    $patient = $this->w['encounter']->patient;

    $response = $this->actingAs($this->w['doctor'])->get("/consultations/{$c->id}")->assertOk();

    $response->assertInertia(fn (Assert $page) => $page
        ->where('endpoints', fn ($endpoints) => ! str_contains(json_encode($endpoints), $patient->uhid)
            && ! str_contains(json_encode($endpoints), rawurlencode($patient->name))));
});

it('lets a nurse read a consultation but not edit it', function () {
    $c = startedConsultation();

    $this->actingAs($this->w['nurse'])
        ->get("/consultations/{$c->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('abilities.edit', false)
            ->where('abilities.sign', false)
            ->where('abilities.add_addendum', false));

    $this->actingAs($this->w['nurse'])->putJson("/consultations/{$c->id}/draft", ['version' => 'x', 'diagnosis' => 'Nope'])->assertForbidden();
    $this->actingAs($this->w['nurse'])->post("/consultations/{$c->id}/sign", ['diagnosis' => 'Nope'])->assertForbidden();
    expect($c->fresh()->diagnosis)->toBeNull();
});

it('refuses show to a doctor who does not own it and to admin, reception and billing', function (string $who) {
    $c = startedConsultation();

    $this->actingAs($this->w[$who])->get("/consultations/{$c->id}")->assertForbidden();
})->with(['otherDoctor', 'admin', 'reception', 'billing']);

it('returns 404 for a consultation in another branch', function () {
    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    Auth::forgetUser();
    $foreign = Consultation::factory()->create(['branch_id' => $other->id]);

    $this->actingAs($this->w['doctor'])->get("/consultations/{$foreign->id}")->assertNotFound();
    $this->actingAs($this->w['nurse'])->get("/consultations/{$foreign->id}")->assertNotFound();
});

/* ------------------------------ draft ----------------------------- */

it('autosaves the draft as JSON and returns a new version', function () {
    $c = startedConsultation();

    $response = $this->actingAs($this->w['doctor'])->putJson("/consultations/{$c->id}/draft", [
        'version' => ConsultationService::version($c),
        'chief_complaint' => 'Sore throat',
        'clinical_notes' => 'Synthetic examination note',
        'diagnosis' => 'Synthetic pharyngitis',
    ])->assertOk()->assertJsonStructure(['saved_at', 'version']);

    $fresh = $c->fresh();
    expect($fresh->diagnosis)->toBe('Synthetic pharyngitis')
        ->and($fresh->notes)->toBe('Synthetic examination note')
        ->and($response->json('version'))->toBe(ConsultationService::version($fresh));
});

it('answers a stale autosave with 409 and the saved draft', function () {
    $c = startedConsultation();
    $stale = ConsultationService::version($c);
    $this->actingAs($this->w['doctor'])->putJson("/consultations/{$c->id}/draft", ['version' => $stale, 'diagnosis' => 'First tab'])->assertOk();

    $this->actingAs($this->w['doctor'])
        ->putJson("/consultations/{$c->id}/draft", ['version' => $stale, 'diagnosis' => 'Second tab'])
        ->assertStatus(409)
        ->assertJsonPath('current.diagnosis', 'First tab')
        ->assertJsonStructure(['message', 'current' => ['version']]);

    expect($c->fresh()->diagnosis)->toBe('First tab');
});

it('requires a version for autosave and refuses other doctors', function () {
    $c = startedConsultation();

    $this->actingAs($this->w['doctor'])->putJson("/consultations/{$c->id}/draft", ['diagnosis' => 'X'])
        ->assertStatus(422)->assertJsonValidationErrors('version');
    $this->actingAs($this->w['otherDoctor'])
        ->putJson("/consultations/{$c->id}/draft", ['version' => ConsultationService::version($c), 'diagnosis' => 'X'])
        ->assertForbidden();
    foreach (['reception', 'admin', 'billing'] as $who) {
        $this->actingAs($this->w[$who])
            ->putJson("/consultations/{$c->id}/draft", ['version' => 'v', 'diagnosis' => 'X'])->assertForbidden();
    }
});

it('rejects autosave once signed', function () {
    $c = signedConsultation();

    $this->actingAs($this->w['doctor'])
        ->putJson("/consultations/{$c->id}/draft", ['version' => ConsultationService::version($c), 'diagnosis' => 'Late'])
        ->assertStatus(409);

    expect($c->fresh()->diagnosis)->toBe('Synthetic dx');
});

it('throttles autosave', function () {
    $c = startedConsultation();
    $route = app('router')->getRoutes()->getByName('consultations.draft');

    expect($route->gatherMiddleware())->toContain('throttle:120,1');
});

/* ------------------------------ sign ------------------------------ */

it('signs over HTTP, completes the encounter and shows the signed page', function () {
    $c = startedConsultation();

    $this->actingAs($this->w['doctor'])
        ->post("/consultations/{$c->id}/sign", [
            'version' => ConsultationService::version($c),
            'chief_complaint' => 'Cough',
            'clinical_notes' => 'Synthetic note',
            'diagnosis' => 'Synthetic bronchitis',
        ])
        ->assertRedirect("/consultations/{$c->id}");

    expect($c->fresh()->status)->toBe(ConsultationStatus::Signed)
        ->and($this->w['encounter']->fresh()->status)->toBe(EncounterStatus::Completed);

    $this->actingAs($this->w['doctor'])->get("/consultations/{$c->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('note.status', 'signed')
            ->where('note.signed_by', $this->w['doctor']->name)
            ->where('abilities.edit', false)
            ->where('abilities.sign', false)
            ->where('abilities.add_addendum', true));
});

it('refuses to sign without a diagnosis', function () {
    $c = startedConsultation();

    $this->actingAs($this->w['doctor'])
        ->post("/consultations/{$c->id}/sign", ['chief_complaint' => 'Cough', 'diagnosis' => ''])
        ->assertSessionHasErrors('diagnosis');

    expect($c->fresh()->status)->toBe(ConsultationStatus::Draft);
});

it('refuses to sign for other doctors, nurses and non-clinical roles', function (string $who) {
    $c = startedConsultation();

    $this->actingAs($this->w[$who])->post("/consultations/{$c->id}/sign", ['diagnosis' => 'X'])->assertForbidden();
    expect($c->fresh()->status)->toBe(ConsultationStatus::Draft);
})->with(['otherDoctor', 'nurse', 'reception', 'admin', 'billing']);

it('answers a repeated sign with a conflict, not a second completion', function () {
    $c = signedConsultation();

    $this->actingAs($this->w['doctor'])->postJson("/consultations/{$c->id}/sign", ['diagnosis' => 'Again'])->assertStatus(409);
    expect(AuditLog::query()->where('action', 'consultation.signed')->count())->toBe(1);
});

/* ----------------------------- addenda ---------------------------- */

it('adds an addendum after signing and lists it on the page', function () {
    $c = signedConsultation();

    $this->actingAs($this->w['doctor'])
        ->post("/consultations/{$c->id}/addenda", ['text' => 'Synthetic follow-up advice'])
        ->assertRedirect("/consultations/{$c->id}");

    $this->actingAs($this->w['doctor'])->get("/consultations/{$c->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->has('note.addenda', 1)
            ->where('note.addenda.0.text', 'Synthetic follow-up advice')
            ->where('note.addenda.0.added_by', $this->w['doctor']->name));
});

it('validates addenda and refuses them on drafts and for other roles', function () {
    $draft = startedConsultation();
    $this->actingAs($this->w['doctor'])->postJson("/consultations/{$draft->id}/addenda", ['text' => 'Long enough text'])->assertStatus(409);

    $signed = signedConsultation();
    $this->actingAs($this->w['doctor'])->postJson("/consultations/{$signed->id}/addenda", ['text' => 'abc'])
        ->assertStatus(422)->assertJsonValidationErrors('text');

    foreach (['nurse', 'reception', 'admin', 'billing'] as $who) {
        $this->actingAs($this->w[$who])->postJson("/consultations/{$signed->id}/addenda", ['text' => 'Long enough text'])->assertForbidden();
    }
});

it('allows another doctor holding consultations.sign to add an addendum', function () {
    $signed = signedConsultation();

    $this->actingAs($this->w['otherDoctor'])
        ->postJson("/consultations/{$signed->id}/addenda", ['text' => 'Second opinion note'])
        ->assertRedirect();

    expect($signed->addenda()->count())->toBe(1)->and($signed->addenda()->first()->author_id)->toBe($this->w['otherDoctor']->id);
});

/* --------------------------- past visits -------------------------- */

function pastSignedVisit(Patient $patient, User $doctor, array $override = []): Consultation
{
    $w = test()->w;
    $encounter = Encounter::factory()->completed()->create([
        'branch_id' => $w['branch']->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
    ]);

    return Consultation::factory()->signed()->create(array_merge([
        'branch_id' => $w['branch']->id,
        'encounter_id' => $encounter->id,
        'doctor_id' => $doctor->id,
        'diagnosis' => 'Synthetic past dx',
        'signed_at' => now()->subDays(3),
    ], $override));
}

it('shows past visits on the page: signed only, same patient, most recent 10', function () {
    $patient = $this->w['encounter']->patient;
    foreach (range(1, 12) as $i) {
        pastSignedVisit($patient, $this->w['doctor'], ['signed_at' => now()->subDays(20 - $i), 'diagnosis' => "Dx {$i}"]);
    }
    Consultation::factory()->create([ // a draft must not appear
        'branch_id' => $this->w['branch']->id,
        'encounter_id' => Encounter::factory()->create(['branch_id' => $this->w['branch']->id, 'patient_id' => $patient->id, 'doctor_id' => $this->w['doctor']->id])->id,
        'diagnosis' => 'Draft dx',
    ]);
    pastSignedVisit(Patient::factory()->create(['branch_id' => $this->w['branch']->id]), $this->w['doctor'], ['diagnosis' => 'Someone else']);
    $c = startedConsultation();

    $this->actingAs($this->w['doctor'])->get("/consultations/{$c->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->has('past_visits', 10)
            ->where('past_visits.0.diagnosis', 'Dx 12')
            ->where('past_visits.9.diagnosis', 'Dx 3'));
});

it('lets a doctor who treated the patient list past visits without a reason', function () {
    $patient = $this->w['encounter']->patient;
    pastSignedVisit($patient, $this->w['doctor']);

    $this->actingAs($this->w['doctor'])->postJson("/patients/{$patient->id}/past-visits")
        ->assertOk()->assertJsonCount(1, 'visits')->assertJsonPath('visits.0.diagnosis', 'Synthetic past dx');

    expect(AuditLog::query()->where('action', 'patient.chart_opened')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'patient.chart_opened_break_glass')->count())->toBe(0);
});

it('requires a reason of at least 10 characters to open a patient the doctor has never treated', function () {
    $patient = Patient::factory()->create(['branch_id' => $this->w['branch']->id]);
    pastSignedVisit($patient, $this->w['otherDoctor']);

    $this->actingAs($this->w['doctor'])->postJson("/patients/{$patient->id}/past-visits")
        ->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->actingAs($this->w['doctor'])->postJson("/patients/{$patient->id}/past-visits", ['reason' => 'too short'])
        ->assertStatus(422)->assertJsonValidationErrors('reason');

    expect(AuditLog::query()->where('action', 'like', 'patient.chart_opened%')->count())->toBe(0);
});

it('audits break-glass access with the reason', function () {
    $patient = Patient::factory()->create(['branch_id' => $this->w['branch']->id]);
    pastSignedVisit($patient, $this->w['otherDoctor']);

    $this->actingAs($this->w['doctor'])
        ->postJson("/patients/{$patient->id}/past-visits", ['reason' => 'Covering colleague during emergency'])
        ->assertOk()->assertJsonCount(1, 'visits');

    $row = AuditLog::query()->where('action', 'patient.chart_opened_break_glass')->firstOrFail();
    expect($row->reason)->toBe('Covering colleague during emergency')
        ->and($row->user_id)->toBe($this->w['doctor']->id)
        ->and((int) $row->entity_id)->toBe($patient->id)
        ->and(json_encode($row->metadata))->not->toContain($patient->name);
});

it('lets a nurse list past visits without break-glass, and refuses reception, admin and billing', function () {
    $patient = $this->w['encounter']->patient;
    pastSignedVisit($patient, $this->w['doctor']);

    $this->actingAs($this->w['nurse'])->postJson("/patients/{$patient->id}/past-visits")->assertOk();

    foreach (['reception', 'admin', 'billing'] as $who) {
        $this->actingAs($this->w[$who])->postJson("/patients/{$patient->id}/past-visits")->assertForbidden();
    }
});

it('returns 404 for a patient in another branch', function () {
    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    Auth::forgetUser();
    $foreign = Patient::factory()->create(['branch_id' => $other->id]);

    $this->actingAs($this->w['doctor'])->postJson("/patients/{$foreign->id}/past-visits", ['reason' => 'Some long reason here'])->assertNotFound();
});

/* ------------------------ vitals on the page ---------------------- */

it('shows only current (non-superseded) vitals to the doctor', function () {
    $this->actingAs($this->w['nurse']);
    $service = app(\App\Services\Vitals\VitalsService::class);
    $first = $service->record($this->w['encounter'], validVitals(), $this->w['nurse']);
    $this->travel(20)->minutes();
    $service->correct($first, validVitals(['pulse' => 99]), $this->w['nurse']);
    $c = startedConsultation();

    $this->actingAs($this->w['doctor'])->get("/consultations/{$c->id}")
        ->assertInertia(fn (Assert $page) => $page->has('vitals', 1)->where('vitals.0.pulse', 99));

    expect(Vital::query()->count())->toBe(2);
});
