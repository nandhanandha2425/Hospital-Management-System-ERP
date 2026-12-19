<?php

use App\Models\Admission;
use App\Models\AuditLog;
use App\Models\Bed;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Phase4DemoSeeder;

it('seeds wards, beds and four admissions consistently, and only once', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(Phase4DemoSeeder::class);

    $beds = Bed::acrossBranches()->get();
    expect($beds)->toHaveCount(16)
        ->and($beds->whereNotNull('occupied_by_admission_id'))->toHaveCount(4)
        ->and($beds->where('is_active', false))->toHaveCount(1)
        ->and(Admission::acrossBranches()->count())->toBe(4)
        // Each occupied bed points at an open admission that points back at the same bed.
        ->and(Admission::acrossBranches()->get()->every(fn ($a) => $a->currentBed?->occupied_by_admission_id === $a->id))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'inpatient.admitted')->count())->toBe(4)
        // The audit rows name the demo receptionist who made the admissions.
        ->and(AuditLog::query()->where('action', 'inpatient.admitted')->whereNull('user_id')->count())->toBe(0);
});

it('refuses to seed in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new Phase4DemoSeeder)->setContainer(app())->__invoke())->toThrow(RuntimeException::class, 'production');
    expect(Bed::acrossBranches()->count())->toBe(0);
});
