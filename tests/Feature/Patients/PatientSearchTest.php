<?php

require_once __DIR__.'/PatientTestHelpers.php';

use App\Models\AuditLog;
use App\Models\Patient;
use App\Services\Patients\DuplicateDecision;
use App\Services\Patients\PatientSearchService;

beforeEach(function () {
    $this->reception = staff('receptionist');
    $this->ramesh = registerAs($this->reception);
    $this->verma = registerAs($this->reception, ['name' => 'Suresh Verma', 'dob' => '1970-01-01', 'mobile' => '9000033333']);
    // Same mobile as Ramesh: families share phones.
    $this->sunita = registerAs($this->reception, ['name' => 'Sunita Sharma', 'gender' => 'female', 'dob' => '1960-02-02']);
    $this->search = fn (string $q) => app(PatientSearchService::class)->search($q, $this->reception)->pluck('id')->all();
});

it('finds by UHID, exact and case-insensitive', function () {
    expect(($this->search)(strtolower($this->verma->uhid)))->toBe([$this->verma->id])
        ->and(($this->search)('BR1-00000'))->toBe([]);
});

it('finds by mobile in any accepted format, returning everyone sharing it', function () {
    expect(($this->search)('+91 90000 12345'))->toBe([$this->ramesh->id, $this->sunita->id])
        ->and(($this->search)('09000033333'))->toBe([$this->verma->id])
        ->and(($this->search)('90000'))->toBe([]);
});

it('finds by name prefix, contains and phonetic variants with deterministic ordering', function () {
    expect(($this->search)('ramesh sharma'))->toBe([$this->ramesh->id])
        ->and(($this->search)('Sharma'))->toBe([$this->ramesh->id, $this->sunita->id])
        ->and(($this->search)('sun'))->toBe([$this->sunita->id])
        ->and(($this->search)('Varma'))->toBe([$this->verma->id])
        ->and(($this->search)('Suresh Varma'))->toBe([$this->verma->id])
        ->and(($this->search)('Sarma'))->toBe([$this->ramesh->id, $this->sunita->id]);
});

it('ranks exact name, then prefix, then contains', function () {
    $prefix = registerAs($this->reception, ['name' => 'Sharmila Rao', 'gender' => 'female', 'dob' => '1990-01-01', 'mobile' => '9000044444']);

    expect(($this->search)('sharm'))->toBe([$prefix->id, $this->ramesh->id, $this->sunita->id]);
});

it('limits results to 20', function () {
    foreach (range(1, 25) as $i) {
        Patient::factory()->create(['branch_id' => $this->ramesh->branch_id, 'name' => 'Kabir Das', 'name_normalized' => 'kabir das', 'name_phonetic' => 'ds kbr']);
    }

    expect(($this->search)('kabir'))->toHaveCount(PatientSearchService::LIMIT);
});

it('redirects merged records to the survivor', function () {
    $twin = registerAs($this->reception, ['mobile' => '9000055555'], DuplicateDecision::override('Registered twice by mistake', $this->ramesh->id));
    $twin->forceFill(['merged_into_id' => $this->ramesh->id])->save();

    expect(($this->search)($twin->uhid))->toBe([$this->ramesh->id])
        ->and(($this->search)('9000055555'))->toBe([$this->ramesh->id])
        ->and(($this->search)('ramesh sharma'))->toBe([$this->ramesh->id]);
});

it('only searches the user\'s branches', function () {
    $br2 = patientBranch('BR2');
    $far = registerAs(staff('receptionist', $br2), ['name' => 'Ramesh Sharma']);

    expect(($this->search)('ramesh'))->toBe([$this->ramesh->id])
        ->and(($this->search)($far->uhid))->toBe([]);
});

it('audits searches with the query type and count only', function () {
    AuditLog::query()->count();
    ($this->search)('Ramesh Sharma');
    ($this->search)('9000012345');

    $logs = AuditLog::query()->where('action', 'patient.searched')->orderBy('id')->get();
    expect($logs->pluck('metadata')->all())->toBe([
        ['query_type' => 'name', 'result_count' => 1],
        ['query_type' => 'mobile', 'result_count' => 2],
    ]);
    expect(auditText())->not->toContain('amesh')->not->toContain('9000012345');
});

it('returns nothing for too-short or junk queries', function () {
    expect(($this->search)('a'))->toBe([])
        ->and(($this->search)('...'))->toBe([])
        ->and(($this->search)('12'))->toBe([]);
});
