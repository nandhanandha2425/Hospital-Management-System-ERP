<?php

use App\Enums\AdmissionEventType;
use App\Enums\AdmissionStatus;
use App\Models\Admission;
use App\Models\AdmissionEvent;
use App\Models\AuditLog;
use App\Models\Bed;
use App\Models\Exceptions\ImmutableRecordException;
use App\Models\Patient;
use App\Models\User;
use App\Models\Ward;
use App\Services\Inpatient\AdmissionService;
use App\Services\Inpatient\InpatientActionRejected;
use App\Services\Rbac\BranchScopeViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Feature\Inpatient\InpatientFixtures;

uses(InpatientFixtures::class);

beforeEach(function () {
    $this->setUpInpatient();
    $this->service = app(AdmissionService::class);
    $this->reception = $this->staff('receptionist');
    $this->nurse = $this->staff('nurse');
    $this->doctor = $this->staff('doctor');
});

/* -------------------------------- admit -------------------------------- */

it('admits a patient into a free bed and records history and audit', function () {
    $bed = $this->bed();
    $patient = $this->patient();

    $admission = $this->service->admit($patient, $bed->id, $this->reception, $this->doctor->id, 'Fever and breathlessness');

    expect($admission->status)->toBe(AdmissionStatus::Admitted)
        ->and($admission->active_patient_id)->toBe($patient->id)
        ->and($admission->attending_doctor_id)->toBe($this->doctor->id)
        ->and($bed->fresh()->occupied_by_admission_id)->toBe($admission->id)
        ->and($bed->fresh()->isAvailable())->toBeFalse();

    $event = AdmissionEvent::query()->sole();
    expect($event->type)->toBe(AdmissionEventType::Admitted)
        ->and($event->to_bed_id)->toBe($bed->id)
        ->and($event->from_bed_id)->toBeNull()
        ->and($event->performed_by)->toBe($this->reception->id);

    $audit = AuditLog::query()->where('action', 'inpatient.admitted')->sole();
    expect((string) $audit->entity_id)->toBe((string) $admission->id)
        ->and(json_encode($audit->metadata))->not->toContain($patient->name)
        ->and($audit->metadata['bed_id'])->toBe($bed->id);
});

it('refuses a bed that is already taken and leaves the first patient where they are', function () {
    $bed = $this->bed();
    $first = $this->admitInto($bed);

    expect(fn () => $this->admitInto($bed))->toThrow(InpatientActionRejected::class, 'just taken');

    expect(Admission::query()->count())->toBe(1)
        ->and($bed->fresh()->occupied_by_admission_id)->toBe($first->id)
        ->and(AdmissionEvent::query()->count())->toBe(1);
});

it('refuses a second admission of a patient who is already admitted, and the second bed stays free', function () {
    $patient = $this->patient();
    $a = $this->bed('G-01');
    $b = $this->bed('G-02');
    $this->service->admit($patient, $a->id, $this->reception, null, 'First stay');

    expect(fn () => $this->service->admit($patient, $b->id, $this->reception, null, 'Again'))
        ->toThrow(InpatientActionRejected::class, 'already admitted');

    expect($b->fresh()->isAvailable())->toBeTrue()->and(Admission::query()->count())->toBe(1);
});

it('refuses out-of-service beds, other-branch beds, merged patients and non-doctors', function () {
    $out = $this->bed('G-03', ['is_active' => false]);
    expect(fn () => $this->admitInto($out))->toThrow(InpatientActionRejected::class, 'out of service');

    $foreign = Bed::factory()->create(['branch_id' => $this->otherBranch()->id]);
    expect(fn () => $this->admitInto($foreign))->toThrow(InpatientActionRejected::class, 'another branch');

    $survivor = $this->patient();
    $merged = $this->patient(['merged_into_id' => $survivor->id]);
    $free = $this->bed('G-04');
    expect(fn () => $this->service->admit($merged, $free->id, $this->reception, null, 'Reason here'))
        ->toThrow(InpatientActionRejected::class, 'merged');

    expect(fn () => $this->service->admit($this->patient(), $free->id, $this->reception, $this->nurse->id, 'Reason here'))
        ->toThrow(InpatientActionRejected::class, 'active doctor');

    expect(fn () => $this->service->admit($this->patient(), 999999, $this->reception, null, 'Reason here'))
        ->toThrow(InpatientActionRejected::class, 'Choose a bed');

    expect(Admission::query()->count())->toBe(0)->and($free->fresh()->isAvailable())->toBeTrue();
});

it('needs the permission and the branch, on the server', function () {
    $bed = $this->bed();

    expect(fn () => $this->service->admit($this->patient(), $bed->id, $this->staff('lab_technician'), null, 'Reason here'))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $this->service->admit($this->patient(), $bed->id, $this->staff('nurse'), null, 'Reason here'))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $this->service->admit($this->patient(), $bed->id, $this->staff('receptionist', $this->otherBranch()), null, 'Reason here'))
        ->toThrow(BranchScopeViolation::class);

    expect(Admission::query()->count())->toBe(0);
});

/* ----------------------------- double booking ---------------------------- */

it('is protected by the database even if the application checks were skipped', function () {
    $a = $this->bed('G-01');
    $b = $this->bed('G-02');
    $first = $this->admitInto($a);

    // Two beds cannot hold the same admission, and one admission cannot sit in two beds.
    expect(fn () => $b->forceFill(['occupied_by_admission_id' => $first->id])->save())->toThrow(UniqueConstraintViolationException::class);

    // A patient cannot have two open admissions.
    expect(fn () => Admission::query()->create([
        'branch_id' => $this->branch->id, 'patient_id' => $first->patient_id, 'active_patient_id' => $first->patient_id,
        'reason' => 'Duplicate', 'admitted_at' => now(), 'admitted_by' => $this->reception->id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('a stale view cannot double book: the second admit re-reads the bed after locking', function () {
    $bed = $this->bed();
    $stale = Bed::query()->find($bed->id); // what a second user's screen showed: a free bed

    $this->admitInto($bed);

    expect($stale->isAvailable())->toBeTrue(); // the stale copy still says "free"
    expect(fn () => $this->service->admit($this->patient(), $stale->id, $this->staff('doctor'), null, 'Reason here'))
        ->toThrow(InpatientActionRejected::class);
    expect(Admission::query()->count())->toBe(1);
});

/* ------------------------------- transfer ------------------------------- */

it('moves the patient and frees the old bed only when the transfer succeeds', function () {
    $from = $this->bed('G-01');
    $to = $this->bed('G-02');
    $admission = $this->admitInto($from);

    $this->service->transfer($admission, $to->id, $this->nurse, 'Needs oxygen point');

    expect($from->fresh()->isAvailable())->toBeTrue()
        ->and($to->fresh()->occupied_by_admission_id)->toBe($admission->id)
        ->and($admission->fresh()->status)->toBe(AdmissionStatus::Admitted);

    $event = AdmissionEvent::query()->where('type', 'transferred')->sole();
    expect($event->from_bed_id)->toBe($from->id)->and($event->to_bed_id)->toBe($to->id)
        ->and($event->reason)->toBe('Needs oxygen point')->and($event->performed_by)->toBe($this->nurse->id);
    expect(AuditLog::query()->where('action', 'inpatient.transferred')->sole()->reason)->toBe('Needs oxygen point');
});

it('keeps the patient in the old bed when the new bed is taken, out of service, the same or in another branch', function () {
    $from = $this->bed('G-01');
    $admission = $this->admitInto($from);
    $taken = $this->bed('G-02');
    $other = $this->admitInto($taken);
    $out = $this->bed('G-03', ['is_active' => false]);
    $foreign = Bed::factory()->create(['branch_id' => $this->otherBranch()->id]);

    foreach ([[$taken->id, 'just taken'], [$out->id, 'out of service'], [$from->id, 'already in that bed'], [$foreign->id, 'another branch'], [999999, 'Choose a bed']] as [$target, $message]) {
        expect(fn () => $this->service->transfer($admission, $target, $this->nurse, 'Needs a quieter room'))
            ->toThrow(InpatientActionRejected::class, $message);
    }

    expect($from->fresh()->occupied_by_admission_id)->toBe($admission->id)
        ->and($taken->fresh()->occupied_by_admission_id)->toBe($other->id)
        ->and(AdmissionEvent::query()->where('type', 'transferred')->count())->toBe(0);
});

it('rolls the whole transfer back if anything fails after the beds were written', function () {
    $from = $this->bed('G-01');
    $to = $this->bed('G-02');
    $admission = $this->admitInto($from);

    $failing = new class extends AdmissionService
    {
        protected function record(Admission $admission, AdmissionEventType $type, ?Bed $from, ?Bed $to, ?string $reason, User $by): void
        {
            throw new RuntimeException('simulated failure after both beds were updated');
        }
    };

    expect(fn () => $failing->transfer($admission, $to->id, $this->nurse, 'Needs oxygen point'))->toThrow(RuntimeException::class);

    expect($from->fresh()->occupied_by_admission_id)->toBe($admission->id) // old bed NOT released
        ->and($to->fresh()->isAvailable())->toBeTrue()                      // new bed NOT taken
        ->and(AdmissionEvent::query()->where('type', 'transferred')->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'inpatient.transferred')->count())->toBe(0);
});

it('lets another patient take a bed that a transfer just freed', function () {
    $from = $this->bed('G-01');
    $to = $this->bed('G-02');
    $admission = $this->admitInto($from);
    $this->service->transfer($admission, $to->id, $this->nurse, 'Needs oxygen point');

    $next = $this->admitInto($from);

    expect($from->fresh()->occupied_by_admission_id)->toBe($next->id);
});

it('only a nurse or someone with transfer rights may transfer', function () {
    $from = $this->bed('G-01');
    $to = $this->bed('G-02');
    $admission = $this->admitInto($from);

    expect(fn () => $this->service->transfer($admission, $to->id, $this->reception, 'Reason here'))->toThrow(AuthorizationException::class);
    expect(fn () => $this->service->transfer($admission, $to->id, $this->doctor, 'Reason here'))->toThrow(AuthorizationException::class);
    expect($from->fresh()->occupied_by_admission_id)->toBe($admission->id);
});

/* ------------------------------- discharge ------------------------------- */

it('discharges, frees the bed, closes the admission and records it', function () {
    $bed = $this->bed();
    $admission = $this->admitInto($bed);

    $this->service->discharge($admission, $this->doctor, 'Recovered, review in one week');

    $fresh = $admission->fresh();
    expect($fresh->status)->toBe(AdmissionStatus::Discharged)
        ->and($fresh->active_patient_id)->toBeNull()
        ->and($fresh->discharged_by)->toBe($this->doctor->id)
        ->and($fresh->discharge_note)->toBe('Recovered, review in one week')
        ->and($fresh->discharged_at)->not->toBeNull()
        ->and($bed->fresh()->isAvailable())->toBeTrue();

    $event = AdmissionEvent::query()->where('type', 'discharged')->sole();
    expect($event->from_bed_id)->toBe($bed->id)->and($event->to_bed_id)->toBeNull();
    expect(AuditLog::query()->where('action', 'inpatient.discharged')->count())->toBe(1);
});

it('refuses a second discharge and any transfer after discharge', function () {
    $bed = $this->bed();
    $other = $this->bed('G-02');
    $admission = $this->admitInto($bed);
    $this->service->discharge($admission, $this->doctor, 'Recovered, review in one week');

    expect(fn () => $this->service->discharge($admission, $this->doctor, 'Again please'))->toThrow(InpatientActionRejected::class, 'already discharged');
    expect(fn () => $this->service->transfer($admission, $other->id, $this->nurse, 'Too late now'))->toThrow(InpatientActionRejected::class, 'already discharged');

    expect(AdmissionEvent::query()->where('type', 'discharged')->count())->toBe(1)->and($other->fresh()->isAvailable())->toBeTrue();
});

it('lets a discharged patient be admitted again, and the bed be reused', function () {
    $bed = $this->bed();
    $first = $this->admitInto($bed);
    $this->service->discharge($first, $this->doctor, 'Recovered, review in one week');

    $second = $this->service->admit(Patient::query()->find($first->patient_id), $bed->id, $this->reception, null, 'Returned with fever');

    expect($second->id)->not->toBe($first->id)->and($bed->fresh()->occupied_by_admission_id)->toBe($second->id)
        ->and(Admission::query()->where('patient_id', $first->patient_id)->count())->toBe(2);
});

it('keeps the history append-only', function () {
    $admission = $this->admitInto($this->bed());
    $event = AdmissionEvent::query()->where('admission_id', $admission->id)->sole();

    expect(fn () => $event->update(['reason' => 'edited']))->toThrow(ImmutableRecordException::class);
    expect(fn () => $event->delete())->toThrow(ImmutableRecordException::class);
    expect(Ward::query()->count())->toBe(1);
});
