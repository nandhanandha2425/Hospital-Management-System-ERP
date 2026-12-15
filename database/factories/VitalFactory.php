<?php

namespace Database\Factories;

use App\Models\Encounter;
use App\Models\Vital;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Vital>
 */
class VitalFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Vital::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'encounter_id' => fn (array $attrs) => Encounter::factory()->create(['branch_id' => $attrs['branch_id']])->id,
            'patient_id' => fn (array $attrs) => Encounter::acrossBranches()->findOrFail($attrs['encounter_id'])->patient_id,
            'recorded_by' => fn (array $attrs) => self::staffId($attrs['branch_id'], 'nurse'),
            'recorded_at' => now(),
            'bp_systolic' => fake()->numberBetween(100, 140),
            'bp_diastolic' => fake()->numberBetween(60, 90),
            'pulse' => fake()->numberBetween(60, 100),
            'temperature_c' => fake()->randomFloat(1, 36.0, 38.5),
            'weight_kg' => fake()->randomFloat(2, 40, 100),
            'height_cm' => fake()->randomFloat(1, 140, 190),
            'spo2' => fake()->numberBetween(94, 100),
            'superseded_by_id' => null,
        ];
    }
}
