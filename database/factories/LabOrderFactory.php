<?php

namespace Database\Factories;

use App\Enums\LabPriority;
use App\Models\Consultation;
use App\Models\LabOrder;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LabOrder> */
class LabOrderFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = LabOrder::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'consultation_id' => fn (array $a) => Consultation::factory()->create(['branch_id' => $a['branch_id']])->id,
            'encounter_id' => fn (array $a) => Consultation::acrossBranches()->findOrFail($a['consultation_id'])->encounter_id,
            'patient_id' => fn (array $a) => Consultation::acrossBranches()->with('encounter')->findOrFail($a['consultation_id'])->encounter->patient_id,
            'ordered_by' => fn (array $a) => Consultation::acrossBranches()->findOrFail($a['consultation_id'])->doctor_id,
            'priority' => LabPriority::Routine,
            'clinical_note' => null,
        ];
    }
}
