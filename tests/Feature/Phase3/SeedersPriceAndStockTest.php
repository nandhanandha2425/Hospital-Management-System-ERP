<?php

use App\Enums\ServicePriceKind;
use App\Models\Branch;
use App\Models\LabTest;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\ServicePrice;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\LabTestSeeder;
use Database\Seeders\PharmacyStockSeeder;
use Database\Seeders\PriceListSeeder;

it('seeds the price list idempotently with a price for every lab test', function () {
    $this->seed(DemoUsersSeeder::class);
    $this->seed(PriceListSeeder::class);
    $count = ServicePrice::acrossBranches()->count();
    $this->seed(PriceListSeeder::class);

    expect(ServicePrice::acrossBranches()->count())->toBe($count);

    $branch = Branch::query()->where('code', 'BR1')->firstOrFail();
    $prices = ServicePrice::acrossBranches()->where('branch_id', $branch->id)->where('kind', ServicePriceKind::LabTest->value)->pluck('price_paise', 'ref_id');

    foreach (LabTest::acrossBranches()->where('branch_id', $branch->id)->get() as $test) {
        expect($prices)->toHaveKey($test->id);
    }

    expect($prices)->toHaveCount(count(LabTestSeeder::NUMERIC) + count(LabTestSeeder::TEXT_TESTS))
        ->and(ServicePrice::acrossBranches()->get()->every(fn ($p) => is_int($p->price_paise) && $p->price_paise > 0))->toBeTrue();
});

it('seeds a default consultation price and a doctor override', function () {
    $this->seed(DemoUsersSeeder::class);
    $this->seed(PriceListSeeder::class);
    $doctor = User::query()->where('email', PriceListSeeder::DOCTOR_EMAIL)->firstOrFail();

    expect(ServicePrice::acrossBranches()->where('kind', 'consultation')->whereNull('ref_id')->value('price_paise'))->toBe(30000)
        ->and(ServicePrice::acrossBranches()->where('kind', 'consultation')->where('ref_id', $doctor->id)->value('price_paise'))->toBe(50000);
});

it('seeds consistent stock for the whole catalogue and is idempotent', function () {
    $this->seed(DemoUsersSeeder::class);
    $this->seed(PharmacyStockSeeder::class);
    $batches = MedicineBatch::acrossBranches()->count();
    $movements = StockMovement::acrossBranches()->count();
    $this->seed(PharmacyStockSeeder::class);

    expect(MedicineBatch::acrossBranches()->count())->toBe($batches)
        ->and(StockMovement::acrossBranches()->count())->toBe($movements);

    $pharmacist = User::query()->where('email', 'pharmacy@example.test')->firstOrFail();

    foreach (Medicine::acrossBranches()->get() as $medicine) {
        $count = MedicineBatch::acrossBranches()->where('medicine_id', $medicine->id)->count();
        expect($count)->toBeBetween(1, 3);
    }

    foreach (MedicineBatch::acrossBranches()->get() as $batch) {
        expect($batch->quantity_on_hand)->toBeGreaterThanOrEqual(0)
            ->and((int) StockMovement::acrossBranches()->where('medicine_batch_id', $batch->id)->sum('quantity'))->toBe($batch->quantity_on_hand)
            ->and($batch->unit_price_paise)->toBeGreaterThan(0)
            ->and($batch->received_by)->toBe($pharmacist->id);
    }
});

it('includes low, expiring, expired and inactive batches', function () {
    $this->seed(DemoUsersSeeder::class);
    $this->seed(PharmacyStockSeeder::class);
    $today = now()->startOfDay();
    $batches = MedicineBatch::acrossBranches()->where('branch_id', Branch::query()->where('code', 'BR1')->value('id'))->get();

    $perMedicine = $batches->where('is_active', true)->where('expiry_date', '>', $today)->groupBy('medicine_id')->map->sum('quantity_on_hand');

    expect($perMedicine->contains(fn ($q) => $q < 20))->toBeTrue()
        ->and($batches->contains(fn ($b) => $b->expiry_date->isBetween($today->copy()->addDays(15), $today->copy()->addDays(25))))->toBeTrue()
        ->and($batches->contains(fn ($b) => $b->expiry_date->lt($today) && $b->quantity_on_hand > 0))->toBeTrue()
        ->and($batches->contains(fn ($b) => ! $b->is_active))->toBeTrue();
});

it('skips stock with a message when the demo pharmacist is missing', function () {
    $this->seed(PharmacyStockSeeder::class);

    expect(MedicineBatch::acrossBranches()->count())->toBe(0);
});
