<?php

namespace App\Services\Scheduling;

use App\Enums\AppointmentStatus;
use App\Enums\VisitType;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * All appointment state changes owned by scheduling:
 * booked -> cancelled, booked -> no_show, and rescheduling (cancel + book).
 * Check-in (booked -> checked_in) belongs to the check-in module.
 *
 * Double booking is prevented twice: an app-level check inside the transaction,
 * and the UNIQUE `appointments.slot_lock` = "{doctor_id}|{slot_start UTC 'Y-m-d H:i:s'}",
 * which is set while the appointment is active and NULLed on cancel / no-show.
 *
 * Audit entries (same transaction) hold record IDs and flags only, never names.
 */
class AppointmentService
{
    public function __construct(private readonly SlotGenerator $slots) {}

    /** The `slot_lock` value for a doctor and slot start. */
    public static function slotLock(int $doctorId, CarbonInterface $slotStart): string
    {
        return $doctorId.'|'.CarbonImmutable::instance($slotStart)->utc()->format('Y-m-d H:i:s');
    }

    /**
     * @throws SchedulingException when a booking rule is broken or the slot is taken
     */
    public function book(
        User $actor,
        int $patientId,
        int $doctorId,
        CarbonInterface $slotStart,
        VisitType $visitType,
        bool $allowSameDayRepeat = false,
        ?string $notes = null,
        ?CarbonInterface $now = null,
    ): Appointment {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $start = CarbonImmutable::instance($slotStart)->utc();

        $patient = Patient::query()->find($patientId);
        if ($patient === null || ! $actor->belongsToBranch($patient->branch_id)) {
            throw new SchedulingException('That patient was not found in your branch.', 'patient_id');
        }
        if ($patient->merged_into_id !== null) {
            throw new SchedulingException('That patient record was merged into another record. Use the surviving record.', 'patient_id');
        }

        $branchId = (int) $patient->branch_id;
        $doctor = User::query()->find($doctorId);
        if ($doctor === null || ! $doctor->isActive() || ! $doctor->hasRole('doctor') || ! $doctor->belongsToBranch($branchId)) {
            throw new SchedulingException('Choose a doctor who works in this branch.', 'doctor_id');
        }

        $horizon = (int) config('hms.booking_horizon_days', 90);
        if ($start > $now->addDays($horizon)) {
            throw new SchedulingException("Appointments can be booked up to {$horizon} days ahead.");
        }

        $slot = $this->slots->find($doctor->id, $start, $branchId, $now);
        if ($slot === null) {
            throw new SchedulingException('The doctor has no schedule covering that time.');
        }
        if ($slot->status === Slot::PAST) {
            throw new SchedulingException('That slot is in the past.');
        }
        if ($slot->status === Slot::TAKEN) {
            throw SchedulingException::conflict();
        }

        try {
            return DB::transaction(function () use ($actor, $patient, $doctor, $slot, $visitType, $allowSameDayRepeat, $notes, $branchId) {
                $lock = self::slotLock($doctor->id, $slot->start);

                if (Appointment::query()->where('slot_lock', $lock)->exists()) {
                    throw SchedulingException::conflict();
                }

                if (! $allowSameDayRepeat && $this->hasActiveOnSameDay($patient->id, $doctor->id, $slot->start)) {
                    throw new SchedulingException(
                        'This patient already has an appointment with this doctor on that day.',
                        'patient_id',
                    );
                }

                $appointment = Appointment::query()->create([
                    'branch_id' => $branchId,
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'slot_start' => $slot->start,
                    'slot_end' => $slot->end,
                    'visit_type' => $visitType,
                    'status' => AppointmentStatus::Booked,
                    'slot_lock' => $lock,
                    'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                    'created_by' => $actor->id,
                ]);

                audit('appointment.created', $appointment, metadata: [
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'visit_type' => $visitType->value,
                    'slot_start' => $slot->start->format('Y-m-d\TH:i:s\Z'),
                    'same_day_repeat_override' => $allowSameDayRepeat,
                ]);

                return $appointment;
            });
        } catch (UniqueConstraintViolationException) {
            // Lost the race on the unique slot_lock index.
            throw SchedulingException::conflict();
        }
    }

    /**
     * @throws SchedulingException
     * @throws AuthorizationException
     */
    public function cancel(User $actor, Appointment $appointment, string $reason): Appointment
    {
        $reason = $this->cleanReason($reason);

        return DB::transaction(function () use ($actor, $appointment, $reason) {
            $locked = $this->lockBooked($actor, $appointment, 'cancelled');

            $this->release($locked, AppointmentStatus::Cancelled, $actor, $reason);

            audit('appointment.cancelled', $locked, $reason, [
                'patient_id' => $locked->patient_id,
                'doctor_id' => $locked->doctor_id,
                'rescheduled' => false,
            ]);

            return $locked;
        });
    }

    /**
     * Cancel the booked appointment and book a new one for the same patient,
     * atomically. The old row stays (status cancelled) as history.
     *
     * @throws SchedulingException
     */
    public function reschedule(
        User $actor,
        Appointment $appointment,
        CarbonInterface $newStart,
        ?int $newDoctorId,
        string $reason,
        bool $allowSameDayRepeat = false,
        ?CarbonInterface $now = null,
    ): Appointment {
        $reason = $this->cleanReason($reason);
        $newDoctorId ??= $appointment->doctor_id;

        if ($newDoctorId === $appointment->doctor_id
            && CarbonImmutable::instance($newStart)->utc()->equalTo($appointment->slot_start)) {
            throw new SchedulingException('Choose a different time than the current appointment.');
        }

        return DB::transaction(function () use ($actor, $appointment, $newStart, $newDoctorId, $reason, $allowSameDayRepeat, $now) {
            $old = $this->lockBooked($actor, $appointment, 'rescheduled');
            $this->release($old, AppointmentStatus::Cancelled, $actor, $reason);

            $new = $this->book(
                $actor,
                $old->patient_id,
                $newDoctorId,
                $newStart,
                $old->visit_type,
                $allowSameDayRepeat,
                $old->notes,
                $now,
            );

            audit('appointment.cancelled', $old, $reason, [
                'patient_id' => $old->patient_id,
                'doctor_id' => $old->doctor_id,
                'rescheduled' => true,
            ]);
            audit('appointment.rescheduled', $new, $reason, [
                'from_appointment_id' => $old->id,
                'patient_id' => $new->patient_id,
                'doctor_id' => $new->doctor_id,
            ]);

            return $new;
        });
    }

    /**
     * Mark a booked appointment no-show once the slot ended plus the grace period.
     * `$actor` is null for the scheduled command.
     *
     * @throws SchedulingException
     */
    public function markNoShow(Appointment $appointment, ?User $actor = null, ?CarbonInterface $now = null): Appointment
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $grace = self::graceMinutes();

        return DB::transaction(function () use ($appointment, $actor, $now, $grace) {
            $locked = $this->lockBooked($actor, $appointment, 'marked as no-show');

            if ($now < $locked->slot_end->addMinutes($grace)) {
                throw new SchedulingException("A no-show can be recorded {$grace} minutes after the slot ends.", 'appointment');
            }

            $this->release($locked, AppointmentStatus::NoShow, $actor, null);

            audit('appointment.no_show', $locked, null, [
                'patient_id' => $locked->patient_id,
                'doctor_id' => $locked->doctor_id,
                'branch_id' => $locked->branch_id,
                'grace_minutes' => $grace,
                'automatic' => $actor === null,
            ]);

            return $locked;
        });
    }

    public static function graceMinutes(): int
    {
        return max(0, (int) config('hms.no_show_grace_minutes', 30));
    }

    /** True when the booked appointment's slot ended and the grace period has passed. */
    public static function isOverdue(Appointment $appointment, ?CarbonInterface $now = null): bool
    {
        return $appointment->status === AppointmentStatus::Booked
            && CarbonImmutable::instance($now ?? now())->utc() >= $appointment->slot_end->addMinutes(self::graceMinutes());
    }

    private function hasActiveOnSameDay(int $patientId, int $doctorId, CarbonImmutable $slotStart): bool
    {
        $day = SlotGenerator::localDay($slotStart);

        return Appointment::query()
            ->where('patient_id', $patientId)
            ->where('doctor_id', $doctorId)
            ->whereNotNull('slot_lock')
            ->where('slot_start', '>=', $day->utc())
            ->where('slot_start', '<', $day->addDay()->startOfDay()->utc())
            ->exists();
    }

    /** Re-read the row under lock and require status booked and (for HTTP actors) branch membership. */
    private function lockBooked(?User $actor, Appointment $appointment, string $verb): Appointment
    {
        $locked = Appointment::query()->lockForUpdate()->find($appointment->id);

        if ($locked === null || ($actor !== null && ! $actor->belongsToBranch($locked->branch_id))) {
            throw new AuthorizationException('This appointment is not in your branch.');
        }

        if ($locked->status !== AppointmentStatus::Booked) {
            throw new SchedulingException("Only booked appointments can be {$verb}.", 'appointment', 409);
        }

        return $locked;
    }

    /** Move a booked row to cancelled / no_show and free its slot. */
    private function release(Appointment $appointment, AppointmentStatus $status, ?User $actor, ?string $reason): void
    {
        $appointment->status = $status;
        $appointment->slot_lock = null;

        if ($status === AppointmentStatus::Cancelled) {
            $appointment->cancelled_at = now();
            $appointment->cancelled_by = $actor?->id;
            $appointment->cancel_reason = $reason;
        }

        $appointment->save();
    }

    private function cleanReason(string $reason): string
    {
        $reason = trim(preg_replace('/\s+/', ' ', $reason) ?? '');

        if ($reason === '') {
            throw new SchedulingException('A reason is required.', 'reason');
        }

        return mb_substr($reason, 0, 255);
    }
}
