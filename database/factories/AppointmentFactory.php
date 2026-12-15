<?php

namespace Database\Factories;

use App\Enums\AppointmentStatus;
use App\Enums\VisitType;
use App\Models\Appointment;
use App\Models\Patient;
use Carbon\CarbonImmutable;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Mirrors what the scheduling service does: `slot_lock` is set while the
 * appointment is active and NULL for cancelled / no-show rows.
 *
 * @extends Factory<Appointment>
 */
class AppointmentFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Appointment::class;

    public function definition(): array
    {
        $start = CarbonImmutable::now('UTC')->addDays(fake()->numberBetween(1, 60))
            ->setTime(fake()->numberBetween(9, 12), fake()->randomElement([0, 15, 30, 45]), 0);

        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'patient_id' => fn (array $attrs) => Patient::factory()->create(['branch_id' => $attrs['branch_id']])->id,
            'doctor_id' => fn (array $attrs) => self::staffId($attrs['branch_id'], 'doctor'),
            'slot_start' => $start,
            'slot_end' => $start->addMinutes(15),
            'visit_type' => VisitType::New,
            'status' => AppointmentStatus::Booked,
            'slot_lock' => function (array $attrs) {
                $status = $attrs['status'] instanceof AppointmentStatus ? $attrs['status'] : AppointmentStatus::from($attrs['status']);

                return in_array($status, [AppointmentStatus::Cancelled, AppointmentStatus::NoShow], true)
                    ? null
                    : $attrs['doctor_id'].'|'.CarbonImmutable::parse($attrs['slot_start'])->utc()->format('Y-m-d H:i:s');
            },
            'cancelled_at' => null,
            'cancelled_by' => null,
            'cancel_reason' => null,
            'notes' => null,
            'created_by' => fn (array $attrs) => self::staffId($attrs['branch_id'], 'receptionist'),
        ];
    }

    public function followUp(): static
    {
        return $this->state(fn () => ['visit_type' => VisitType::FollowUp]);
    }

    public function cancelled(): static
    {
        return $this->state(fn () => [
            'status' => AppointmentStatus::Cancelled,
            'cancelled_at' => now(),
            'cancelled_by' => fn (array $resolved) => self::staffId($resolved['branch_id'], 'receptionist'),
            'cancel_reason' => 'Patient asked to reschedule',
        ]);
    }
}
