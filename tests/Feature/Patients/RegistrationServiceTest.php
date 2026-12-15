<?php

require_once __DIR__.'/PatientTestHelpers.php';

use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\UhidCounter;
use App\Services\Patients\DuplicateDecision;
use App\Services\Patients\DuplicateDetector;
use App\Services\Patients\DuplicateMatch;
use App\Services\Patients\DuplicatePatientException;
use App\Services\Patients\PatientIdentity;
use App\Services\Patients\PatientRegistrationService;
use App\Services\Patients\UhidGenerator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->reception = staff('receptionist');
});

it('registers a patient with UHID, normalized keys, dedup key and an audit row', function () {
    $patient = registerAs($this->reception, ['name' => 'Mr.  Ramesh   SHARMA', 'mobile' => '+91 90000 12345']);

    expect($patient->wasRecentlyCreated)->toBeTrue()
        ->and($patient->uhid)->toBe('BR1-000001')
        ->and($patient->name)->toBe('Mr. Ramesh SHARMA')
        ->and($patient->name_normalized)->toBe('ramesh sharma')
        ->and($patient->name_phonetic)->toBe('rms srm')
        ->and($patient->mobile)->toBe('9000012345')
        ->and($patient->created_by)->toBe($this->reception->id)
        ->and($patient->dedup_key)->toBe(hash('sha256', implode('|', [$patient->branch_id, 'ramesh sharma', '1985-04-12', 'male', '9000012345'])));

    $log = AuditLog::query()->where('action', 'patient.created')->sole();
    expect($log->entity_id)->toBe((string) $patient->id)
        ->and($log->user_id)->toBe($this->reception->id);
});

it('allocates sequential UHIDs per branch that are never reused', function () {
    $br2 = patientBranch('BR2');
    $gen = app(UhidGenerator::class);
    $seen = [];

    for ($i = 0; $i < 60; $i++) {
        $seen[] = $gen->next(patientBranch());
        $seen[] = $gen->next($br2);
    }

    expect(array_unique($seen))->toHaveCount(120)
        ->and($seen[0])->toBe('BR1-000001')->and($seen[1])->toBe('BR2-000001')
        ->and($seen[118])->toBe('BR1-000060')->and($seen[119])->toBe('BR2-000060');
    expect(UhidCounter::query()->where('branch_id', $br2->id)->value('last_number'))->toBe(60);
});

it('skips a UHID that is already taken and does not reuse a rolled-back number', function () {
    Patient::factory()->create(['branch_id' => patientBranch()->id, 'uhid' => 'BR1-000001']);

    expect(app(UhidGenerator::class)->next(patientBranch()))->toBe('BR1-000002');

    try {
        DB::transaction(function () {
            app(UhidGenerator::class)->next(patientBranch()); // BR1-000003, then rolled back
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    // Rolled back with the patient insert, so the number was never handed out.
    expect(app(UhidGenerator::class)->next(patientBranch()))->toBe('BR1-000003');
});

it('blocks a hard duplicate (same normalized name, DOB and gender) without a decision', function () {
    $existing = registerAs($this->reception);

    try {
        registerAs($this->reception, ['name' => 'Shri RAMESH sharma.', 'mobile' => '9000099999']);
        $this->fail('Expected a duplicate');
    } catch (DuplicatePatientException $e) {
        expect($e->hasHardMatch())->toBeTrue()
            ->and($e->patientIds())->toBe([$existing->id])
            ->and($e->matches[0]->reasons)->toContain(DuplicateMatch::REASON_SAME_IDENTITY)
            ->and($e->getMessage())->not->toContain('amesh')->not->toContain('9000');
    }

    expect(Patient::query()->count())->toBe(1);
});

it('requires an override reason of at least 10 characters', function () {
    registerAs($this->reception);

    expect(fn () => registerAs($this->reception, [], DuplicateDecision::override('twins')))
        ->toThrow(ValidationException::class);
    expect(fn () => registerAs($this->reception, [], DuplicateDecision::override('          ')))
        ->toThrow(ValidationException::class);
    expect(Patient::query()->count())->toBe(1);
});

it('creates the patient on override, links it and audits the reason', function () {
    $existing = registerAs($this->reception);

    $twin = registerAs($this->reception, ['mobile' => '9000054321'], DuplicateDecision::override('Twins, checked ID cards', $existing->id));

    expect($twin->wasRecentlyCreated)->toBeTrue()
        ->and($twin->id)->not->toBe($existing->id)
        ->and($twin->dedup_key)->toBeNull()
        ->and($twin->duplicate_of_patient_id)->toBe($existing->id)
        ->and($twin->duplicate_override_reason)->toBe('Twins, checked ID cards');

    $log = AuditLog::query()->where('action', 'patient.duplicate_override')->sole();
    expect($log->entity_id)->toBe((string) $twin->id)
        ->and($log->reason)->toBe('Twins, checked ID cards')
        ->and($log->metadata['matched_patient_id'])->toBe($existing->id)
        ->and($log->metadata['tier'])->toBe('hard');
});

it('returns the existing patient for use_existing without creating a row', function () {
    $existing = registerAs($this->reception);

    $result = registerAs($this->reception, [], DuplicateDecision::useExisting($existing->id));

    expect($result->id)->toBe($existing->id)
        ->and($result->wasRecentlyCreated)->toBeFalse()
        ->and(Patient::query()->count())->toBe(1);
    expect(AuditLog::query()->where('action', 'patient.duplicate_reused')->where('entity_id', (string) $existing->id)->exists())->toBeTrue();
});

it('refuses use_existing for a patient that is not one of the matches', function () {
    registerAs($this->reception);
    $other = registerAs($this->reception, ['name' => 'Anita Desai', 'gender' => 'female']);

    expect(fn () => registerAs($this->reception, [], DuplicateDecision::useExisting($other->id)))
        ->toThrow(ValidationException::class);
});

it('treats a duplicate inserted between the check and the save as a duplicate (unique key race)', function () {
    // The concurrent request's row is committed...
    $other = Patient::factory()->create([
        'branch_id' => patientBranch()->id,
        'name' => 'Ramesh Sharma',
        'name_normalized' => 'ramesh sharma',
        'dob' => '1985-04-12',
        'gender' => 'male',
        'mobile' => '9000012345',
    ]);
    // ...but our check ran before that commit, so it saw nothing (a stale check).
    app()->instance(DuplicateDetector::class, new class extends DuplicateDetector
    {
        public function find(PatientIdentity $identity, array $excludeIds = []): array
        {
            return [];
        }
    });

    try {
        registerAs($this->reception);
        $this->fail('Expected a duplicate');
    } catch (DuplicatePatientException $e) {
        expect($e->hasHardMatch())->toBeTrue()
            ->and($e->patientIds())->toBe([$other->id])
            ->and($e->matches[0]->reasons)->toBe([DuplicateMatch::REASON_SAME_DEDUP_KEY]);
    }

    expect(Patient::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'patient.created')->count())->toBe(0);
});

it('does not block on a shared mobile alone', function () {
    registerAs($this->reception, ['name' => 'Sunita Sharma', 'gender' => 'female', 'dob' => '1960-01-01']);

    $child = registerAs($this->reception, ['name' => 'Rohan Sharma', 'dob' => '2001-01-01']);

    expect($child->wasRecentlyCreated)->toBeTrue()->and(Patient::query()->where('mobile', '9000012345')->count())->toBe(2);
});

it('runs the duplicate check again on update of identity fields', function () {
    $a = registerAs($this->reception);
    $b = registerAs($this->reception, ['name' => 'Anita Desai', 'gender' => 'female', 'dob' => '1990-01-01']);
    $service = app(PatientRegistrationService::class);

    expect(fn () => $service->update($b, ['name' => 'Ramesh Sharma', 'gender' => 'male', 'dob' => '1985-04-12'], $this->reception))
        ->toThrow(DuplicatePatientException::class);

    // Non-identity edits do not re-check, and the patient never matches itself.
    $service->update($a, ['guardian_name' => 'Kamala Sharma', 'guardian_relation' => 'Mother'], $this->reception);
    $updated = $service->update($a, ['mobile' => '9000077777'], $this->reception);
    expect($updated->dedup_key)->toBe(hash('sha256', implode('|', [$a->branch_id, 'ramesh sharma', '1985-04-12', 'male', '9000077777'])));

    $fields = AuditLog::query()->where('action', 'patient.updated')->get()->pluck('metadata.fields')->all();
    expect($fields)->toBe([['guardian_name', 'guardian_relation'], ['mobile']]);
});

it('validates the registration input', function (array $overrides, string $field) {
    try {
        registerAs($this->reception, $overrides);
        $this->fail('Expected a validation error');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($field);
        // Messages never echo the submitted values.
        expect(json_encode($e->errors()))->not->toContain('12345');
    }
})->with([
    'name missing' => [['name' => ''], 'name'],
    'name without letters' => [['name' => '12 .,'], 'name'],
    'gender missing' => [['gender' => null], 'gender'],
    'gender invalid' => [['gender' => 'x'], 'gender'],
    'no dob or age' => [['dob' => null], 'dob'],
    'dob in future' => [['dob' => '2999-01-01'], 'dob'],
    'dob bad format' => [['dob' => '12/04/1985'], 'dob'],
    'age out of range' => [['dob' => null, 'age_years_approx' => 150], 'age_years_approx'],
    'mobile missing' => [['mobile' => ''], 'mobile'],
    'mobile 9 digits' => [['mobile' => '900001234'], 'mobile'],
    'mobile starts with 5' => [['mobile' => '5000012345'], 'mobile'],
    'mobile 11 digits' => [['mobile' => '90000123456'], 'mobile'],
    'mobile letters' => [['mobile' => '90000abcde'], 'mobile'],
    'minor needs guardian name' => [['dob' => now()->subYears(10)->format('Y-m-d')], 'guardian_name'],
    'minor needs guardian relation' => [['dob' => now()->subYears(10)->format('Y-m-d'), 'guardian_name' => 'Kamala'], 'guardian_relation'],
    'approx minor needs guardian' => [['dob' => null, 'age_years_approx' => 12], 'guardian_name'],
]);

it('accepts valid mobile formats and approximate ages', function (string $mobile) {
    $p = registerAs($this->reception, ['mobile' => $mobile, 'dob' => null, 'age_years_approx' => 40, 'name' => 'Approx Person']);

    expect($p->mobile)->toBe('9000012345')->and($p->dob)->toBeNull()->and($p->age_years_approx)->toBe(40)->and($p->dedup_key)->toBeNull();
})->with(['9000012345', '+919000012345', '+91 90000 12345', '09000012345', '919000012345', '90000-12345']);

it('registers a minor with guardian details', function () {
    $p = registerAs($this->reception, [
        'name' => 'Baby Diya', 'gender' => 'female', 'dob' => now()->subYears(3)->format('Y-m-d'),
        'guardian_name' => 'Meera Rao', 'guardian_relation' => 'Mother',
    ]);

    expect($p->guardian_relation)->toBe('Mother');
});

it('refuses users without patients.create, and branches the user is not in', function () {
    $doctor = staff('doctor');
    $this->actingAs($doctor);
    expect(fn () => app(PatientRegistrationService::class)->register(patientData(), $doctor))
        ->toThrow(AuthorizationException::class);

    $br2 = patientBranch('BR2');
    $this->actingAs($this->reception);
    expect(fn () => app(PatientRegistrationService::class)->register(patientData(['branch_id' => $br2->id]), $this->reception))
        ->toThrow(AuthorizationException::class);
});

it('never writes names, mobiles or dates of birth into the audit trail', function () {
    $a = registerAs($this->reception);
    registerAs($this->reception, ['mobile' => '9000054321'], DuplicateDecision::override('Twins, verified at desk', $a->id));
    registerAs($this->reception, [], DuplicateDecision::useExisting($a->id));

    $text = auditText();
    expect($text)->not->toContain('amesh')->not->toContain('harma')
        ->not->toContain('9000012345')->not->toContain('9000054321')->not->toContain('1985');
});
