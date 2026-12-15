<?php

namespace Database\Factories;

use App\Models\Consultation;
use App\Models\ConsultationAddendum;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConsultationAddendum>
 */
class ConsultationAddendumFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = ConsultationAddendum::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'consultation_id' => fn (array $attrs) => Consultation::factory()->signed()->create(['branch_id' => $attrs['branch_id']])->id,
            'author_id' => fn (array $attrs) => Consultation::acrossBranches()->findOrFail($attrs['consultation_id'])->doctor_id,
            'body' => 'Synthetic test addendum. Not real patient data.',
        ];
    }
}
