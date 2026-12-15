<?php

namespace Database\Factories;

use App\Enums\Gender;
use App\Models\Patient;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic patients only (invented names, 90000xxxxx mobiles).
 *
 * @extends Factory<Patient>
 */
class PatientFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Patient::class;

    public function definition(): array
    {
        $name = self::fakeName();
        $normalized = mb_strtolower(preg_replace('/\s+/', ' ', trim($name)));

        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'uhid' => self::fakeUhid(),
            'name' => $name,
            'name_normalized' => $normalized,
            'name_phonetic' => metaphone($normalized),
            'dob' => fake()->dateTimeBetween('-80 years', '-1 year')->format('Y-m-d'),
            'age_years_approx' => null,
            'gender' => fake()->randomElement(Gender::cases()),
            'mobile' => self::fakeMobile(),
            'guardian_name' => null,
            'guardian_relation' => null,
            'abha_id' => null,
            // Same recipe the patients service uses: sha256(branch|name_normalized|dob|gender|mobile).
            'dedup_key' => fn (array $attrs) => $attrs['dob'] === null ? null : hash('sha256', implode('|', [
                $attrs['branch_id'],
                $attrs['name_normalized'],
                $attrs['dob'],
                $attrs['gender'] instanceof Gender ? $attrs['gender']->value : $attrs['gender'],
                $attrs['mobile'],
            ])),
            'duplicate_of_patient_id' => null,
            'duplicate_override_reason' => null,
            'merged_into_id' => null,
            'created_by' => fn (array $attrs) => self::staffId($attrs['branch_id'], 'receptionist'),
        ];
    }

    /** Date of birth unknown: age is approximate and there is no dedup key. */
    public function approximateAge(?int $years = null): static
    {
        return $this->state(fn () => [
            'dob' => null,
            'age_years_approx' => $years ?? fake()->numberBetween(1, 90),
        ]);
    }

    public function minor(): static
    {
        return $this->state(fn () => [
            'dob' => fake()->dateTimeBetween('-12 years', '-1 year')->format('Y-m-d'),
            'guardian_name' => self::fakeName(),
            'guardian_relation' => 'parent',
        ]);
    }
}
