<?php

namespace Database\Factories;

use App\Models\Dispensing;
use App\Models\Prescription;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Dispensing> */
class DispensingFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Dispensing::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'prescription_id' => fn (array $a) => Prescription::factory()->create(['branch_id' => $a['branch_id']])->id,
            'patient_id' => fn (array $a) => Prescription::acrossBranches()->findOrFail($a['prescription_id'])->patient_id,
            'encounter_id' => fn (array $a) => Prescription::acrossBranches()->findOrFail($a['prescription_id'])->encounter_id,
            'dispensed_by' => fn (array $a) => self::staffId($a['branch_id'], 'pharmacist'),
            'dispensed_at' => now(),
            'note' => null,
        ];
    }
}
