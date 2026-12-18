<?php

use App\Enums\StockMovementType;
use App\Models\Branch;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Pharmacy\StockService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

function pharmacist(string ...$roles): User
{
    $branch = Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main Branch', 'is_active' => true]);

    return User::factory()->withRoles(...($roles ?: ['pharmacist']))->inBranch($branch)->create();
}

it('receives a batch and writes a ledger row', function () {
    $actor = pharmacist();
    $medicine = Medicine::factory()->create();

    $batch = app(StockService::class)->receive($actor, $medicine, [
        'batch_no' => 'B1', 'expiry_date' => now()->addYear()->toDateString(), 'unit_price_paise' => 300, 'quantity' => 50,
    ]);

    expect($batch->quantity_on_hand)->toBe(50)
        ->and(StockMovement::where('medicine_batch_id', $batch->id)->first()->type)->toBe(StockMovementType::Receipt);
});

it('refuses an expired batch, a zero quantity and a duplicate batch number', function () {
    $actor = pharmacist();
    $medicine = Medicine::factory()->create();
    $service = app(StockService::class);
    $ok = ['batch_no' => 'B1', 'expiry_date' => now()->addYear()->toDateString(), 'unit_price_paise' => 300, 'quantity' => 5];

    expect(fn () => $service->receive($actor, $medicine, [...$ok, 'expiry_date' => now()->subDay()->toDateString()]))->toThrow(ValidationException::class);
    expect(fn () => $service->receive($actor, $medicine, [...$ok, 'quantity' => 0]))->toThrow(ValidationException::class);
    $service->receive($actor, $medicine, $ok);
    expect(fn () => $service->receive($actor, $medicine, $ok))->toThrow(ValidationException::class);
});

it('consumes earliest expiry first, skips expired and inactive batches, never goes negative', function () {
    $actor = pharmacist();
    $medicine = Medicine::factory()->create();
    $late = MedicineBatch::factory()->create(['medicine_id' => $medicine->id, 'branch_id' => $medicine->branch_id, 'expiry_date' => now()->addMonths(10)->toDateString(), 'quantity_on_hand' => 10]);
    $soon = MedicineBatch::factory()->create(['medicine_id' => $medicine->id, 'branch_id' => $medicine->branch_id, 'expiry_date' => now()->addMonths(2)->toDateString(), 'quantity_on_hand' => 4]);
    MedicineBatch::factory()->create(['medicine_id' => $medicine->id, 'branch_id' => $medicine->branch_id, 'expiry_date' => now()->subDay()->toDateString(), 'quantity_on_hand' => 99]);
    MedicineBatch::factory()->create(['medicine_id' => $medicine->id, 'branch_id' => $medicine->branch_id, 'is_active' => false, 'quantity_on_hand' => 99]);

    $allocation = app(StockService::class)->consume($actor, $medicine, 6, 'dispensing', 1);

    expect($allocation)->toHaveCount(2)
        ->and($allocation[0]['batch']->is($soon))->toBeTrue()->and($allocation[0]['quantity'])->toBe(4)
        ->and($allocation[1]['batch']->is($late))->toBeTrue()->and($allocation[1]['quantity'])->toBe(2)
        ->and($soon->refresh()->quantity_on_hand)->toBe(0)
        ->and($late->refresh()->quantity_on_hand)->toBe(8);

    expect(fn () => app(StockService::class)->consume($actor, $medicine, 9, 'dispensing', 2))->toThrow(ValidationException::class);
    expect($late->refresh()->quantity_on_hand)->toBe(8); // untouched by the refused request
});

it('adjusts and writes off only with the adjust permission and a reason', function () {
    $plain = pharmacist();
    $head = pharmacist('pharmacist', 'head_pharmacist');
    $batch = MedicineBatch::factory()->create(['quantity_on_hand' => 10]);
    $service = app(StockService::class);

    expect(fn () => $service->adjust($plain, $batch, -1, 'count'))->toThrow(AuthorizationException::class);
    expect(fn () => $service->adjust($head, $batch, -1, ' '))->toThrow(ValidationException::class);
    expect(fn () => $service->adjust($head, $batch, -11, 'count'))->toThrow(ValidationException::class);

    expect($service->adjust($head, $batch, -3, 'stock count')->quantity_on_hand)->toBe(7);

    $written = $service->writeOff($head, $batch->refresh(), 'damaged');
    expect($written->quantity_on_hand)->toBe(0)->and($written->is_active)->toBeFalse()
        ->and(StockMovement::where('medicine_batch_id', $batch->id)->pluck('type')->map->value->all())
        ->toBe(['adjustment', 'write_off']);
});

it('keeps ledger and money rows append-only', function () {
    $actor = pharmacist();
    $medicine = Medicine::factory()->create();
    $batch = app(StockService::class)->receive($actor, $medicine, ['batch_no' => 'B9', 'expiry_date' => now()->addYear()->toDateString(), 'unit_price_paise' => 100, 'quantity' => 5]);
    $movement = StockMovement::where('medicine_batch_id', $batch->id)->firstOrFail();

    expect(fn () => $movement->update(['quantity' => 99]))->toThrow(LogicException::class);
    expect(fn () => $movement->delete())->toThrow(LogicException::class);
});
