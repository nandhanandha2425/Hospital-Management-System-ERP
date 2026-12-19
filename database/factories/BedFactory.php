<?php

namespace Database\Factories;

use App\Models\Bed;
use App\Models\Ward;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Bed> */
class BedFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Bed::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'ward_id' => fn (array $a) => Ward::factory()->create(['branch_id' => $a['branch_id']])->id,
            'code' => 'B-'.fake()->unique()->numerify('####'),
            'is_active' => true,
            'occupied_by_admission_id' => null,
        ];
    }

    public function outOfService(): static
    {
        return $this->state(['is_active' => false]);
    }
}
