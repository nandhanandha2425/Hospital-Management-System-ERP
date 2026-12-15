<?php

namespace Database\Factories;

use App\Models\DoctorSchedule;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DoctorSchedule>
 */
class DoctorScheduleFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = DoctorSchedule::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'doctor_id' => fn (array $attrs) => self::staffId($attrs['branch_id'], 'doctor'),
            'weekday' => fake()->numberBetween(0, 6),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'slot_minutes' => 15,
            'valid_from' => null,
            'valid_to' => null,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
