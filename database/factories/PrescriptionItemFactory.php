<?php

namespace Database\Factories;

use App\Models\Prescription;
use App\Models\PrescriptionItem;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PrescriptionItem> */
class PrescriptionItemFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = PrescriptionItem::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'prescription_id' => fn (array $a) => Prescription::factory()->create(['branch_id' => $a['branch_id']])->id,
            'medicine_id' => null,
            'medicine_name' => 'Paracetamol',
            'strength' => '500 mg',
            'form' => 'tablet',
            'dose' => '1 tablet',
            'frequency' => '1-0-1',
            'duration_days' => 3,
            'route' => 'oral',
            'instructions' => 'after food',
            'position' => 0,
        ];
    }
}
