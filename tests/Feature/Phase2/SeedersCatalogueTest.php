<?php

use App\Models\Branch;
use App\Models\LabTest;
use App\Models\Medicine;
use Database\Seeders\LabTestSeeder;
use Database\Seeders\MedicineSeeder;

it('seeds the lab catalogue idempotently', function () {
    $this->seed(LabTestSeeder::class);
    $first = LabTest::acrossBranches()->count();
    $this->seed(LabTestSeeder::class);

    expect($first)->toBe(count(LabTestSeeder::NUMERIC) + count(LabTestSeeder::TEXT_TESTS))
        ->and($first)->toBeGreaterThanOrEqual(40)
        ->and(LabTest::acrossBranches()->count())->toBe($first);
});

it('seeds the catalogue into every active branch and skips inactive ones', function () {
    $this->seed(LabTestSeeder::class);
    $second = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    $closed = Branch::query()->create(['code' => 'BR9', 'name' => 'Closed', 'is_active' => false]);

    $this->seed(LabTestSeeder::class);
    $this->seed(MedicineSeeder::class);

    expect(LabTest::acrossBranches()->where('branch_id', $second->id)->count())->toBe(LabTest::acrossBranches()->where('branch_id', Branch::query()->where('code', 'BR1')->value('id'))->count())
        ->and(LabTest::acrossBranches()->where('branch_id', $closed->id)->count())->toBe(0)
        ->and(Medicine::acrossBranches()->where('branch_id', $second->id)->count())->toBeGreaterThanOrEqual(60);
});

it('gives every active test a code and name, and sensible ranges', function () {
    $this->seed(LabTestSeeder::class);
    $tests = LabTest::acrossBranches()->where('is_active', true)->get();

    expect($tests)->not->toBeEmpty();

    foreach ($tests as $test) {
        expect($test->code)->not->toBeEmpty()->and($test->name)->not->toBeEmpty();

        if ($test->is_numeric) {
            expect($test->ref_low)->not->toBeNull()->and($test->ref_high)->not->toBeNull()
                ->and((float) $test->ref_low)->toBeLessThanOrEqual((float) $test->ref_high);

            if ($test->critical_low !== null) {
                expect((float) $test->critical_low)->toBeLessThan((float) $test->ref_low);
            }

            if ($test->critical_high !== null) {
                expect((float) $test->critical_high)->toBeGreaterThan((float) $test->ref_high);
            }
        } else {
            expect($test->ref_text)->not->toBeEmpty()
                ->and($test->ref_low)->toBeNull()
                ->and($test->critical_low)->toBeNull()
                ->and($test->critical_high)->toBeNull();
        }
    }
});

it('seeds the medicine catalogue idempotently with no duplicates', function () {
    $this->seed(MedicineSeeder::class);
    $first = Medicine::acrossBranches()->count();
    $this->seed(MedicineSeeder::class);

    $keys = Medicine::acrossBranches()->get()->map(fn ($m) => implode('|', [$m->branch_id, $m->name, $m->strength, $m->form]));

    expect($first)->toBeGreaterThanOrEqual(60)
        ->and(Medicine::acrossBranches()->count())->toBe($first)
        ->and($keys->unique()->count())->toBe($first)
        ->and(Medicine::acrossBranches()->whereNull('generic_name')->count())->toBe(0);
});
