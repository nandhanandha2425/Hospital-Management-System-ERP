<?php

namespace Database\Factories;

use App\Models\Medicine;
use App\Models\MedicineBatch;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MedicineBatch> */
class MedicineBatchFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = MedicineBatch::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'medicine_id' => fn (array $a) => Medicine::factory()->create(['branch_id' => $a['branch_id']])->id,
            'batch_no' => 'B'.fake()->unique()->numerify('#####'),
            'expiry_date' => now()->addMonths(12)->toDateString(),
            'unit_price_paise' => 250,
            'received_quantity' => 100,
            'quantity_on_hand' => 100,
            'supplier_name' => 'Synthetic Supplier',
            'received_at' => now(),
            'received_by' => fn (array $a) => self::staffId($a['branch_id'], 'pharmacist'),
            'is_active' => true,
        ];
    }
}
