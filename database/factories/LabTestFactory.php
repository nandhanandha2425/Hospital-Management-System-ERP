<?php

namespace Database\Factories;

use App\Models\LabTest;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LabTest> */
class LabTestFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = LabTest::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'code' => 'T'.fake()->unique()->numerify('####'),
            'name' => 'Synthetic test '.fake()->unique()->numerify('###'),
            'category' => 'biochemistry',
            'specimen' => 'blood',
            'unit' => 'g/dL',
            'ref_low' => '13.00',
            'ref_high' => '17.00',
            'ref_text' => null,
            'critical_low' => '7.00',
            'critical_high' => '20.00',
            'is_numeric' => true,
            'is_active' => true,
        ];
    }
}
