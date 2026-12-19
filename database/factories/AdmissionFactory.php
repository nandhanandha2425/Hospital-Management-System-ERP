<?php

namespace Database\Factories;

use App\Enums\AdmissionStatus;
use App\Models\Admission;
use App\Models\Patient;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds an admission row only. It does NOT put the patient in a bed: use
 * AdmissionService::admit() for that, so bed, history and audit stay consistent.
 *
 * @extends Factory<Admission>
 */
class AdmissionFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Admission::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'patient_id' => fn (array $a) => Patient::factory()->create(['branch_id' => $a['branch_id']])->id,
            'active_patient_id' => fn (array $a) => $a['patient_id'],
            'status' => AdmissionStatus::Admitted,
            'reason' => 'Synthetic admission reason',
            'admitted_at' => now(),
            'admitted_by' => fn (array $a) => self::staffId($a['branch_id'], 'nurse'),
        ];
    }
}
