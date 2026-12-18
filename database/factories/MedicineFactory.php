<?php

namespace Database\Factories;

use App\Models\Medicine;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Medicine> */
class MedicineFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Medicine::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'name' => fake()->randomElement(['Paracetamol', 'Amoxicillin', 'Cetirizine', 'Omeprazole', 'Metformin', 'Amlodipine', 'Azithromycin', 'Ibuprofen']).' '.fake()->unique()->numerify('######').' mg',
            'generic_name' => null,
            'strength' => fake()->numerify('###').' mg',
            'form' => fake()->randomElement(['tablet', 'capsule', 'syrup']),
            'is_active' => true,
        ];
    }
}
