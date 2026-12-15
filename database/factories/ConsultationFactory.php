<?php

namespace Database\Factories;

use App\Enums\ConsultationStatus;
use App\Models\Consultation;
use App\Models\Encounter;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic placeholder clinical text only.
 *
 * @extends Factory<Consultation>
 */
class ConsultationFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Consultation::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'encounter_id' => fn (array $attrs) => Encounter::factory()->create(['branch_id' => $attrs['branch_id']])->id,
            'doctor_id' => fn (array $attrs) => Encounter::acrossBranches()->findOrFail($attrs['encounter_id'])->doctor_id,
            'chief_complaint' => 'Synthetic test complaint: mild fever for two days',
            'notes' => 'Synthetic test note. Not real patient data.',
            'diagnosis' => 'Synthetic test diagnosis',
            'status' => ConsultationStatus::Draft,
            'signed_at' => null,
            'signed_by' => null,
        ];
    }

    /** Created already signed (inserted as signed, so no update guard is involved). */
    public function signed(): static
    {
        return $this->state(fn () => [
            'status' => ConsultationStatus::Signed,
            'signed_at' => now(),
            'signed_by' => fn (array $resolved) => $resolved['doctor_id'],
        ]);
    }
}
