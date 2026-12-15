<?php

namespace Database\Factories;

use App\Models\UhidCounter;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UhidCounter>
 */
class UhidCounterFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = UhidCounter::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'last_number' => 0,
        ];
    }
}
