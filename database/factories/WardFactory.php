<?php

namespace Database\Factories;

use App\Models\Ward;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Ward> */
class WardFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Ward::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'name' => 'Ward '.fake()->unique()->numerify('####'),
            'is_active' => true,
        ];
    }
}
