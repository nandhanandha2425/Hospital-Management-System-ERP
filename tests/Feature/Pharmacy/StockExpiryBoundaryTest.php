<?php

use App\Models\Branch;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\User;
use App\Services\Opd\OpdClock;
use App\Services\Pharmacy\StockService;
use Illuminate\Validation\ValidationException;

it('does not dispense a batch that expires today (hospital-local date)', function () {
    $branch = Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main Branch', 'is_active' => true]);
    $actor = User::factory()->withRoles('pharmacist')->inBranch($branch)->create();
    $medicine = Medicine::factory()->create();
    MedicineBatch::factory()->create([
        'medicine_id' => $medicine->id, 'branch_id' => $medicine->branch_id,
        'expiry_date' => app(OpdClock::class)->today(), 'quantity_on_hand' => 10,
    ]);

    expect(fn () => app(StockService::class)->consume($actor, $medicine, 1, 'dispensing', 1))->toThrow(ValidationException::class);
});
