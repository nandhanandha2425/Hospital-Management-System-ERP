<?php

use App\Enums\LabItemStatus;
use App\Enums\LabResultStatus;
use App\Models\Consultation;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\Patient;
use App\Models\Prescription;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\Phase1DemoSeeder;
use Database\Seeders\Phase2DemoSeeder;
use Database\Seeders\Support\DemoRoster;

function seedPhase2Demo(): void
{
    test()->seed(DemoUsersSeeder::class);
    test()->seed(Phase1DemoSeeder::class);
    test()->seed(Phase2DemoSeeder::class);
}

it('skips with a message when the Phase 1 demo data is absent', function () {
    $this->seed(Phase2DemoSeeder::class);

    expect(LabOrder::acrossBranches()->count())->toBe(0)
        ->and(Prescription::acrossBranches()->count())->toBe(0);
});

it('creates demo orders over every status and is idempotent', function () {
    seedPhase2Demo();
    $counts = [LabOrder::acrossBranches()->count(), LabOrderItem::acrossBranches()->count(), LabResult::acrossBranches()->count(), Prescription::acrossBranches()->count()];

    $this->seed(Phase2DemoSeeder::class);

    expect([LabOrder::acrossBranches()->count(), LabOrderItem::acrossBranches()->count(), LabResult::acrossBranches()->count(), Prescription::acrossBranches()->count()])->toBe($counts)
        ->and($counts[3])->toBeGreaterThanOrEqual(3);

    $statuses = LabOrderItem::acrossBranches()->pluck('status')->map(fn ($s) => $s->value)->unique();

    foreach (['ordered', 'collected', 'received', 'entered', 'approved'] as $status) {
        expect($statuses)->toContain($status);
    }

    expect(LabOrderItem::acrossBranches()->where('rejection_count', 1)->where('status', LabItemStatus::Ordered)->exists())->toBeTrue()
        ->and(Consultation::acrossBranches()->where('status', 'draft')->exists())->toBeTrue()
        ->and(Consultation::acrossBranches()->where('status', 'signed')->exists())->toBeTrue();

    LabOrderItem::acrossBranches()->whereNotNull('accession_no')->pluck('accession_no')->each(
        fn ($no) => expect($no)->toMatch('/^LBR1-\d{6}-\d{4}$/'),
    );
});

it('never lets an approver approve their own entry', function () {
    seedPhase2Demo();
    $approved = LabResult::acrossBranches()->where('status', LabResultStatus::Approved)->get();

    expect($approved)->not->toBeEmpty();

    foreach ($approved as $result) {
        expect($result->approved_by)->not->toBeNull()->and($result->approved_by)->not->toBe($result->entered_by);
    }
});

it('stays synthetic: demo mobiles and demo-marked clinical text only', function () {
    seedPhase2Demo();

    Patient::acrossBranches()->pluck('mobile')->each(fn ($m) => expect(DemoRoster::isDemoMobile($m))->toBeTrue());
    expect(Prescription::acrossBranches()->where('advice', 'not like', 'Synthetic demo%')->count())->toBe(0)
        ->and(LabOrder::acrossBranches()->where('clinical_note', 'not like', 'Synthetic demo%')->count())->toBe(0);
});
