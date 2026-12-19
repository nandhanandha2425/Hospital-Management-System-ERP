<?php

namespace Database\Factories;

use App\Enums\PrescriptionStatus;
use App\Models\Consultation;
use App\Models\Prescription;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Prescription> */
class PrescriptionFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Prescription::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'consultation_id' => fn (array $a) => Consultation::factory()->create(['branch_id' => $a['branch_id']])->id,
            'encounter_id' => fn (array $a) => Consultation::acrossBranches()->findOrFail($a['consultation_id'])->encounter_id,
            'patient_id' => fn (array $a) => Consultation::acrossBranches()->with('encounter')->findOrFail($a['consultation_id'])->encounter->patient_id,
            'doctor_id' => fn (array $a) => Consultation::acrossBranches()->findOrFail($a['consultation_id'])->doctor_id,
            'status' => PrescriptionStatus::Active,
            'advice' => null,
            'signed_at' => now(),
            'signed_by' => fn (array $a) => Consultation::acrossBranches()->findOrFail($a['consultation_id'])->doctor_id,
        ];
    }

    /** A draft prescription the doctor has not signed yet. */
    public function unsigned(): static
    {
        return $this->state(fn () => ['signed_at' => null, 'signed_by' => null]);
    }
}
