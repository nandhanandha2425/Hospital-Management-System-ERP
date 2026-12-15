<?php

namespace Database\Factories;

use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Enums\EncounterType;
use App\Enums\FeeStatus;
use App\Models\Appointment;
use App\Models\Encounter;
use App\Models\Patient;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Walk-in encounter by default. Tokens are random-unique per factory run; the
 * real check-in service allocates them from `token_counters`.
 *
 * @extends Factory<Encounter>
 */
class EncounterFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Encounter::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'patient_id' => fn (array $attrs) => Patient::factory()->create(['branch_id' => $attrs['branch_id']])->id,
            'doctor_id' => fn (array $attrs) => self::staffId($attrs['branch_id'], 'doctor'),
            'appointment_id' => null,
            'type' => EncounterType::Opd,
            'source' => EncounterSource::WalkIn,
            'status' => EncounterStatus::Waiting,
            'token_date' => now()->toDateString(),
            'token_no' => fake()->unique()->numberBetween(1, 1000000),
            'queue_priority' => 0,
            'queue_reorder_reason' => null,
            'checked_in_at' => now(),
            'called_at' => null,
            'started_at' => null,
            'completed_at' => null,
            'cancelled_at' => null,
            'cancel_reason' => null,
            'fee_status' => FeeStatus::Pending,
            'checked_in_by' => fn (array $attrs) => self::staffId($attrs['branch_id'], 'receptionist'),
        ];
    }

    /** Check-in of a booked appointment: copies patient, doctor and branch from it. */
    public function forAppointment(?Appointment $appointment = null): static
    {
        return $this->state(function () use ($appointment) {
            $appointment ??= Appointment::factory()->create();

            return [
                'branch_id' => $appointment->branch_id,
                'patient_id' => $appointment->patient_id,
                'doctor_id' => $appointment->doctor_id,
                'appointment_id' => $appointment->id,
                'source' => EncounterSource::Appointment,
                'token_date' => $appointment->slot_start->toDateString(),
            ];
        });
    }

    public function inConsult(): static
    {
        return $this->state(fn () => [
            'status' => EncounterStatus::InConsult,
            'called_at' => now(),
            'started_at' => now(),
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'status' => EncounterStatus::Completed,
            'called_at' => now(),
            'started_at' => now(),
            'completed_at' => now(),
        ]);
    }
}
