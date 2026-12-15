<?php

require_once __DIR__.'/PatientTestHelpers.php';

use App\Models\Patient;
use App\Services\Patients\DuplicateDecision;
use App\Services\Patients\DuplicateMatch;
use App\Services\Patients\DuplicatePatientException;
use App\Services\Patients\PatientAge;
use App\Services\Patients\PatientRegistrationService;

beforeEach(function () {
    $this->reception = staff('receptionist');
    $this->actingAs($this->reception);
    $this->check = fn (array $overrides) => app(PatientRegistrationService::class)->check(patientData($overrides), $this->reception);
});

it('reports a hard match on same normalized name, DOB and gender', function () {
    $p = registerAs($this->reception);

    $matches = ($this->check)(['name' => 'Dr. ramesh  sharma', 'mobile' => '9000099999']);

    expect($matches)->toHaveCount(1)
        ->and($matches[0]->patient->id)->toBe($p->id)
        ->and($matches[0]->tier)->toBe(DuplicateMatch::TIER_HARD)
        ->and($matches[0]->reasons)->toContain(DuplicateMatch::REASON_SAME_IDENTITY);
});

it('reports a possible match for a phonetic variant with the same gender and DOB or age within a year', function () {
    $p = registerAs($this->reception);

    foreach ([
        ['name' => 'Ramesh Sarma', 'dob' => '1985-04-12'],
        ['name' => 'Ramesh Sarma', 'dob' => '1985-11-30'],
        ['name' => 'Sharma Ramesh', 'dob' => null, 'age_years_approx' => PatientAge::fromDob('1985-04-12') + 1],
    ] as $variant) {
        $matches = ($this->check)([...$variant, 'mobile' => '9000099999']);
        expect($matches)->toHaveCount(1)
            ->and($matches[0]->patient->id)->toBe($p->id)
            ->and($matches[0]->tier)->toBe(DuplicateMatch::TIER_POSSIBLE)
            ->and($matches[0]->reasons)->toBe([DuplicateMatch::REASON_SIMILAR_NAME_AGE]);
    }
});

it('does not match a phonetic variant of another gender or a different age', function () {
    registerAs($this->reception);

    expect(($this->check)(['name' => 'Ramesh Sarma', 'gender' => 'female', 'mobile' => '9000099999']))->toBe([])
        ->and(($this->check)(['name' => 'Ramesh Sarma', 'dob' => '1983-01-01', 'mobile' => '9000099999']))->toBe([])
        ->and(($this->check)(['name' => 'Ramesh Sarma', 'dob' => null, 'age_years_approx' => 60, 'mobile' => '9000099999']))->toBe([]);
});

it('reports a possible match on same normalized name and same mobile', function () {
    $p = registerAs($this->reception);

    $matches = ($this->check)(['dob' => '1999-01-01']);

    expect($matches)->toHaveCount(1)
        ->and($matches[0]->tier)->toBe(DuplicateMatch::TIER_POSSIBLE)
        ->and($matches[0]->reasons)->toBe([DuplicateMatch::REASON_SAME_NAME_MOBILE])
        ->and($matches[0]->patient->id)->toBe($p->id);
});

it('never matches on mobile alone', function () {
    registerAs($this->reception);

    expect(($this->check)(['name' => 'Kavya Nair', 'gender' => 'female']))->toBe([]);
});

it('combines reasons and ranks hard matches first', function () {
    $soft = registerAs($this->reception, ['name' => 'Ramesh Varma', 'mobile' => '9000011111']);
    $hard = registerAs($this->reception, ['name' => 'Ramesh Verma', 'mobile' => '9000022222'],
        DuplicateDecision::override('Different person, checked ID', $soft->id));

    $matches = ($this->check)(['name' => 'Ramesh Verma', 'mobile' => '9000022222']);

    expect(array_map(fn ($m) => $m->patient->id, $matches))->toBe([$hard->id, $soft->id])
        ->and($matches[0]->reasons)->toBe([DuplicateMatch::REASON_SAME_IDENTITY, DuplicateMatch::REASON_SIMILAR_NAME_AGE, DuplicateMatch::REASON_SAME_NAME_MOBILE])
        ->and($matches[1]->tier)->toBe(DuplicateMatch::TIER_POSSIBLE);
});

it('reports a merged record as its survivor, once', function () {
    $survivor = registerAs($this->reception, ['name' => 'Ramesh K Sharma']);
    $loser = Patient::factory()->create([
        'branch_id' => $survivor->branch_id, 'name' => 'Ramesh Sharma', 'name_normalized' => 'ramesh sharma',
        'name_phonetic' => 'rms srm', 'dob' => '1985-04-12', 'gender' => 'male', 'mobile' => '9000012345',
        'dedup_key' => null, 'merged_into_id' => $survivor->id,
    ]);

    $matches = ($this->check)([]);

    expect($matches)->toHaveCount(1)
        ->and($matches[0]->patient->id)->toBe($survivor->id)
        ->and($matches[0]->tier)->toBe(DuplicateMatch::TIER_HARD);
    expect($loser->id)->not->toBe($survivor->id);
});

it('only looks inside the same branch', function () {
    $br2 = patientBranch('BR2');
    $other = staff('receptionist', $br2);
    registerAs($other);

    $this->actingAs($this->reception);
    expect(($this->check)([]))->toBe([]);
});

it('re-runs the check at save time, so a stale form cannot bypass it', function () {
    // The form's live check ran while the registry was empty...
    expect(($this->check)([]))->toBe([]);
    // ...then someone else registered the same person.
    registerAs(staff('receptionist'));

    $this->actingAs($this->reception);
    expect(fn () => app(PatientRegistrationService::class)->register(patientData(), $this->reception))
        ->toThrow(DuplicatePatientException::class);
});
