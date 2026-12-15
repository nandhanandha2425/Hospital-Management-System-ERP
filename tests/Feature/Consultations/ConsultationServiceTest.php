<?php

use App\Enums\ConsultationStatus;
use App\Enums\EncounterStatus;
use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\ConsultationAddendum;
use App\Models\Encounter;
use App\Models\Patient;
use App\Services\Consultations\ConsultationConflict;
use App\Services\Consultations\ConsultationService;
use App\Services\Consultations\DraftConflict;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/helpers.php';

const NOTE_TEXT = 'Zebra-stripe synthetic finding in left knee';
const DIAGNOSIS_TEXT = 'Quokka synthetic syndrome';

beforeEach(function () {
    $this->w = clinicWorld();
    $this->service = app(ConsultationService::class);
    $this->actingAs($this->w['doctor']);
});

function openConsultation(): Consultation
{
    return test()->service->open(test()->w['encounter'], test()->w['doctor']);
}

function draftFields(array $override = []): array
{
    return array_merge([
        'chief_complaint' => 'Synthetic complaint',
        'clinical_notes' => NOTE_TEXT,
        'diagnosis' => DIAGNOSIS_TEXT,
    ], $override);
}

it('opens a draft consultation and calls the waiting patient in', function () {
    $consultation = openConsultation();

    expect($consultation->status)->toBe(ConsultationStatus::Draft)
        ->and($consultation->doctor_id)->toBe($this->w['doctor']->id)
        ->and($consultation->encounter_id)->toBe($this->w['encounter']->id);

    $encounter = $this->w['encounter']->fresh();
    expect($encounter->status)->toBe(EncounterStatus::InConsult)->and($encounter->called_at)->not->toBeNull();
    expect(AuditLog::query()->where('action', 'queue.called_in')->count())->toBe(1);
});

it('resumes the same consultation when opened again and does not call in twice', function () {
    $first = openConsultation();
    $second = openConsultation();

    expect($second->id)->toBe($first->id)
        ->and(Consultation::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'queue.called_in')->count())->toBe(1);
});

it('audits the chart open with ids only and the reason when one is given', function () {
    $this->service->open($this->w['encounter'], $this->w['doctor'], 'Follow-up review');

    $row = AuditLog::query()->where('action', 'patient.chart_opened')->firstOrFail();

    expect($row->entity_type)->toBe((new Patient)->getMorphClass())
        ->and((int) $row->entity_id)->toBe($this->w['encounter']->patient_id)
        ->and($row->user_id)->toBe($this->w['doctor']->id)
        ->and($row->reason)->toBe('Follow-up review')
        ->and($row->metadata['encounter_id'])->toBe($this->w['encounter']->id);

    $this->service->open($this->w['encounter'], $this->w['doctor']);
    expect(AuditLog::query()->where('action', 'patient.chart_opened')->latest('id')->first()->reason)->toBeNull();
});

it('only lets the encounter\'s own doctor with consultations.create open it', function () {
    expect(fn () => $this->service->open($this->w['encounter'], $this->w['otherDoctor']))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $this->service->open($this->w['encounter'], $this->w['nurse']))
        ->toThrow(AuthorizationException::class);

    expect(Consultation::query()->count())->toBe(0)
        ->and($this->w['encounter']->fresh()->status)->toBe(EncounterStatus::Waiting);
});

it('refuses to open a consultation for a cancelled or completed encounter without one', function (EncounterStatus $status) {
    $encounter = Encounter::factory()->create([
        'branch_id' => $this->w['branch']->id,
        'doctor_id' => $this->w['doctor']->id,
        'status' => $status,
    ]);

    expect(fn () => $this->service->open($encounter, $this->w['doctor']))->toThrow(ConsultationConflict::class);
})->with([EncounterStatus::Cancelled, EncounterStatus::Completed]);

it('saves draft fields and keeps the notes encrypted at rest', function () {
    $consultation = openConsultation();
    $saved = $this->service->saveDraft($consultation, $this->w['doctor'], draftFields(), ConsultationService::version($consultation));

    expect($saved->notes)->toBe(NOTE_TEXT)->and($saved->diagnosis)->toBe(DIAGNOSIS_TEXT);

    $raw = DB::table('consultations')->where('id', $consultation->id)->value('notes');
    expect($raw)->not->toContain('Zebra');
});

it('keeps fields that are not sent', function () {
    $consultation = openConsultation();
    $v1 = $this->service->saveDraft($consultation, $this->w['doctor'], draftFields(), ConsultationService::version($consultation));
    $v2 = $this->service->saveDraft($v1, $this->w['doctor'], ['diagnosis' => 'Changed'], ConsultationService::version($v1));

    expect($v2->diagnosis)->toBe('Changed')->and($v2->notes)->toBe(NOTE_TEXT);
});

it('detects a conflicting autosave from a stale version and writes nothing', function () {
    $consultation = openConsultation();
    $stale = ConsultationService::version($consultation);

    $this->service->saveDraft($consultation, $this->w['doctor'], draftFields(), $stale);

    try {
        $this->service->saveDraft($consultation, $this->w['doctor'], draftFields(['diagnosis' => 'Overwrite']), $stale);
        $this->fail('Expected a conflict.');
    } catch (DraftConflict $conflict) {
        expect($conflict->current->diagnosis)->toBe(DIAGNOSIS_TEXT);
    }

    expect($consultation->fresh()->diagnosis)->toBe(DIAGNOSIS_TEXT);
});

it('detects a conflict even when two saves land in the same second', function () {
    $consultation = openConsultation();
    $v0 = ConsultationService::version($consultation);

    $a = $this->service->saveDraft($consultation, $this->w['doctor'], ['diagnosis' => 'A'], $v0);
    $b = $this->service->saveDraft($a, $this->w['doctor'], ['diagnosis' => 'B'], ConsultationService::version($a));

    expect(fn () => $this->service->saveDraft($b, $this->w['doctor'], ['diagnosis' => 'C'], ConsultationService::version($a)))
        ->toThrow(DraftConflict::class);
});

it('only lets the owning doctor save the draft', function () {
    $consultation = openConsultation();
    $version = ConsultationService::version($consultation);

    expect(fn () => $this->service->saveDraft($consultation, $this->w['otherDoctor'], draftFields(), $version))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $this->service->saveDraft($consultation, $this->w['nurse'], draftFields(), $version))
        ->toThrow(AuthorizationException::class);
});

it('signs: requires a diagnosis, stamps signer and time, and completes the encounter', function () {
    $consultation = openConsultation();

    expect(fn () => $this->service->sign($consultation, $this->w['doctor'], ['diagnosis' => '  ']))
        ->toThrow(ValidationException::class);
    expect($consultation->fresh()->status)->toBe(ConsultationStatus::Draft)
        ->and($this->w['encounter']->fresh()->status)->toBe(EncounterStatus::InConsult);

    $signed = $this->service->sign($consultation, $this->w['doctor'], draftFields());

    expect($signed->status)->toBe(ConsultationStatus::Signed)
        ->and($signed->signed_by)->toBe($this->w['doctor']->id)
        ->and($signed->signed_at)->not->toBeNull()
        ->and($signed->notes)->toBe(NOTE_TEXT);

    $encounter = $this->w['encounter']->fresh();
    expect($encounter->status)->toBe(EncounterStatus::Completed)->and($encounter->completed_at)->not->toBeNull();

    expect(AuditLog::query()->where('action', 'consultation.signed')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'encounter.completed')->count())->toBe(1);
});

it('signs a draft that already holds a diagnosis without new data', function () {
    $consultation = openConsultation();
    $this->service->saveDraft($consultation, $this->w['doctor'], draftFields(), ConsultationService::version($consultation));

    expect($this->service->sign($consultation, $this->w['doctor'])->status)->toBe(ConsultationStatus::Signed);
});

it('only lets the owning doctor with consultations.sign sign', function () {
    $consultation = openConsultation();

    expect(fn () => $this->service->sign($consultation, $this->w['otherDoctor'], draftFields()))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $this->service->sign($consultation, $this->w['nurse'], draftFields()))
        ->toThrow(AuthorizationException::class);
});

it('does not sign when the encounter cannot be completed (all or nothing)', function () {
    $consultation = openConsultation();
    $this->w['encounter']->forceFill(['status' => EncounterStatus::Cancelled])->save();

    expect(fn () => $this->service->sign($consultation, $this->w['doctor'], draftFields()))
        ->toThrow(ConsultationConflict::class);
    expect($consultation->fresh()->status)->toBe(ConsultationStatus::Draft);
});

it('calls a released (waiting) patient back in before completing on sign', function () {
    $consultation = openConsultation();
    app(\App\Services\Opd\EncounterStateMachine::class)->release($this->w['encounter'], $this->w['doctor']);

    $this->service->sign($consultation, $this->w['doctor'], draftFields());

    expect($this->w['encounter']->fresh()->status)->toBe(EncounterStatus::Completed);
});

it('is immutable after signing, even through the service or the model', function () {
    $consultation = $this->service->sign(openConsultation(), $this->w['doctor'], draftFields());
    $version = ConsultationService::version($consultation);

    expect(fn () => $this->service->saveDraft($consultation, $this->w['doctor'], ['diagnosis' => 'Tampered'], $version))
        ->toThrow(ConsultationConflict::class);
    expect(fn () => $this->service->sign($consultation, $this->w['doctor'], ['diagnosis' => 'Tampered']))
        ->toThrow(ConsultationConflict::class);

    expect(fn () => $consultation->forceFill(['diagnosis' => 'Tampered'])->save())
        ->toThrow(\App\Models\Exceptions\ImmutableRecordException::class);
    expect(fn () => $consultation->forceFill(['status' => ConsultationStatus::Draft])->save())
        ->toThrow(\App\Models\Exceptions\ImmutableRecordException::class);
    expect(fn () => $consultation->delete())->toThrow(\App\Models\Exceptions\ImmutableRecordException::class);

    expect($consultation->fresh()->diagnosis)->toBe(DIAGNOSIS_TEXT);
});

it('adds addenda to a signed consultation, append-only, with author and time', function () {
    $signed = $this->service->sign(openConsultation(), $this->w['doctor'], draftFields());

    $addendum = $this->service->addAddendum($signed, $this->w['doctor'], 'Synthetic correction to the plan');

    expect($addendum->author_id)->toBe($this->w['doctor']->id)
        ->and($addendum->created_at)->not->toBeNull()
        ->and($addendum->consultation_id)->toBe($signed->id);

    expect(fn () => $addendum->forceFill(['body' => 'edited'])->save())
        ->toThrow(\App\Models\Exceptions\ImmutableRecordException::class);
    expect(fn () => $addendum->delete())->toThrow(\App\Models\Exceptions\ImmutableRecordException::class);

    $this->service->addAddendum($signed, $this->w['doctor'], 'A second correction');
    expect(ConsultationAddendum::query()->count())->toBe(2)
        ->and($signed->fresh()->diagnosis)->toBe(DIAGNOSIS_TEXT);

    expect(AuditLog::query()->where('action', 'consultation.addendum_added')->count())->toBe(2);
});

it('lets another doctor with consultations.sign add an addendum, but not a nurse', function () {
    $signed = $this->service->sign(openConsultation(), $this->w['doctor'], draftFields());

    $this->actingAs($this->w['otherDoctor']);
    $addendum = $this->service->addAddendum($signed, $this->w['otherDoctor'], 'Reviewed by a colleague');
    expect($addendum->author_id)->toBe($this->w['otherDoctor']->id);

    $this->actingAs($this->w['nurse']);
    expect(fn () => $this->service->addAddendum($signed, $this->w['nurse'], 'Nurse addendum attempt'))
        ->toThrow(AuthorizationException::class);
    $this->actingAs($this->w['reception']);
    expect(fn () => $this->service->addAddendum($signed, $this->w['reception'], 'Reception attempt'))
        ->toThrow(AuthorizationException::class);
});

it('rejects an addendum on a draft or with too little text', function () {
    $consultation = openConsultation();

    expect(fn () => $this->service->addAddendum($consultation, $this->w['doctor'], 'Too early to correct'))
        ->toThrow(ConsultationConflict::class);

    $signed = $this->service->sign($consultation, $this->w['doctor'], draftFields());
    expect(fn () => $this->service->addAddendum($signed, $this->w['doctor'], 'abc'))
        ->toThrow(ValidationException::class);
});

it('never puts clinical text, names or mobile numbers into the audit trail', function () {
    $consultation = openConsultation();
    $this->service->saveDraft($consultation, $this->w['doctor'], draftFields(), ConsultationService::version($consultation));
    $signed = $this->service->sign($consultation, $this->w['doctor']);
    $this->service->addAddendum($signed, $this->w['doctor'], 'Quokka addendum text');

    $patient = $this->w['encounter']->patient;
    $dump = AuditLog::query()->get()->map(fn ($row) => json_encode([$row->metadata, $row->reason, $row->entity_type, $row->entity_id]))->implode("\n");

    foreach ([NOTE_TEXT, DIAGNOSIS_TEXT, 'Synthetic complaint', 'Quokka addendum text', $patient->name, $patient->mobile, $patient->uhid] as $secret) {
        expect($dump)->not->toContain($secret);
    }

    expect(AuditLog::query()->where('action', 'like', 'consultation.%')->count())->toBeGreaterThanOrEqual(4);
});

it('throttles autosave audit rows', function () {
    $consultation = openConsultation();
    $v = $consultation;
    foreach (['a', 'b', 'c'] as $text) {
        $v = $this->service->saveDraft($v, $this->w['doctor'], ['diagnosis' => $text], ConsultationService::version($v));
    }

    expect(AuditLog::query()->where('action', 'consultation.draft_saved')->count())->toBe(1);
});
