<?php

namespace App\Services\Opd;

use App\Enums\AppointmentStatus;
use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Enums\EncounterType;
use App\Enums\FeeStatus;
use App\Models\Appointment;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\User;
use App\Services\Rbac\BranchScopeViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Check-in: turns a booked appointment (or a walk-in) into a waiting
 * Encounter with a per-doctor, per-day token, in ONE transaction.
 *
 * Concurrency: the appointment row and the doctor's token counter row are
 * locked for the whole transaction. UNIQUE encounters.appointment_id and
 * UNIQUE (doctor_id, token_date, token_no) are the backstops: if a racing
 * request still wins, the loser's transaction rolls back (including its token
 * increment) and the winner's encounter is returned. A check-in is therefore
 * idempotent: calling it again returns the same encounter, never a new token.
 */
class CheckInService
{
    public const PERMISSION = 'appointments.checkin';

    public function __construct(
        private readonly TokenService $tokens,
        private readonly OpdClock $clock,
    ) {}

    public function checkInAppointment(Appointment $appointment, User $by): Encounter
    {
        $this->assertMayCheckIn($by, (int) $appointment->branch_id);
        $appointmentId = (int) $appointment->getKey();

        try {
            return $this->withOneRetry(fn () => $this->checkInLocked($appointmentId, $by));
        } catch (UniqueConstraintViolationException $e) {
            // Still colliding after a retry: return the winner's encounter if there is one.
            return Encounter::acrossBranches()->where('appointment_id', $appointmentId)->first() ?? throw $e;
        }
    }

    public function registerWalkIn(Patient $patient, User $doctor, User $by): Encounter
    {
        $branchId = (int) $patient->branch_id;
        $this->assertMayCheckIn($by, $branchId);

        if (! $doctor->isActive() || ! $doctor->hasRole('doctor') || ! $doctor->belongsToBranch($branchId)) {
            throw OpdActionRejected::notADoctor();
        }

        return $this->withOneRetry(function () use ($patient, $doctor, $by, $branchId) {
            $fresh = Patient::acrossBranches()->whereKey($patient->getKey())->firstOrFail();
            $this->assertPatientUsable($fresh, $branchId);

            $day = $this->clock->today();
            $doctorId = (int) $doctor->getKey();

            // Serialises this doctor's check-ins for the day, so the duplicate check below cannot race.
            $this->tokens->lockCounter($doctorId, $day, $branchId);
            $this->assertNotAlreadyQueued((int) $fresh->getKey(), $doctorId, $day);

            return $this->createEncounter($fresh, $doctorId, $branchId, $day, EncounterSource::WalkIn, null, $by);
        });
    }

    /**
     * Run in a transaction; on a unique-index collision (a racing request
     * committed first) the transaction has rolled back completely, so run it
     * once more: the retry sees the winner (idempotent return or duplicate
     * rejection) or allocates the next free token.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function withOneRetry(callable $work): mixed
    {
        try {
            return DB::transaction($work);
        } catch (UniqueConstraintViolationException) {
            return DB::transaction($work);
        }
    }

    private function checkInLocked(int $appointmentId, User $by): Encounter
    {
        $appointment = Appointment::acrossBranches()->whereKey($appointmentId)->lockForUpdate()->firstOrFail();
        $branchId = (int) $appointment->branch_id;

        $existing = Encounter::acrossBranches()->where('appointment_id', $appointmentId)->first();
        if ($existing !== null) {
            return $existing; // idempotent: same encounter, same token
        }

        if ($appointment->status !== AppointmentStatus::Booked) {
            throw OpdActionRejected::appointmentNotBooked($appointment->status->value);
        }

        $patient = Patient::acrossBranches()->whereKey($appointment->patient_id)->firstOrFail();
        $this->assertPatientUsable($patient, $branchId);

        $now = $this->clock->now();
        $slot = $appointment->slot_start->setTimezone($this->clock->timezone());
        if ($slot->toDateString() !== $now->toDateString()) {
            throw OpdActionRejected::notToday();
        }
        $early = $this->clock->checkinEarlyMinutes();
        if ($now->lt($slot->subMinutes($early))) {
            throw OpdActionRejected::tooEarly($early);
        }

        $day = $now->toDateString();
        $doctorId = (int) $appointment->doctor_id;
        $this->tokens->lockCounter($doctorId, $day, $branchId);
        $this->assertNotAlreadyQueued((int) $patient->getKey(), $doctorId, $day);

        $encounter = $this->createEncounter($patient, $doctorId, $branchId, $day, EncounterSource::Appointment, $appointmentId, $by);

        $appointment->status = AppointmentStatus::CheckedIn;
        $appointment->save();

        return $encounter;
    }

    private function createEncounter(
        Patient $patient,
        int $doctorId,
        int $branchId,
        string $day,
        EncounterSource $source,
        ?int $appointmentId,
        User $by,
    ): Encounter {
        $tokenNo = $this->tokens->next($doctorId, $day, $branchId);

        $encounter = Encounter::query()->create([
            'branch_id' => $branchId,
            'patient_id' => $patient->getKey(),
            'doctor_id' => $doctorId,
            'appointment_id' => $appointmentId,
            'type' => EncounterType::Opd,
            'source' => $source,
            'status' => EncounterStatus::Waiting,
            'token_date' => $day,
            'token_no' => $tokenNo,
            'queue_priority' => 0,
            'checked_in_at' => now(),
            'fee_status' => FeeStatus::Pending,
            'checked_in_by' => $by->getKey(),
        ]);

        audit('opd.checked_in', $encounter, null, [
            'source' => $source->value,
            'appointment_id' => $appointmentId,
            'patient_id' => (int) $patient->getKey(),
            'doctor_id' => $doctorId,
            'queue_number' => $tokenNo,
        ]);

        return $encounter;
    }

    private function assertMayCheckIn(User $by, int $branchId): void
    {
        if (! $by->hasPermission(self::PERMISSION)) {
            throw new AuthorizationException('You may not check patients in.');
        }
        if (! $by->belongsToBranch($branchId)) {
            throw new BranchScopeViolation('You cannot check in patients at another branch.');
        }
    }

    private function assertPatientUsable(Patient $patient, int $branchId): void
    {
        if ($patient->merged_into_id !== null) {
            throw OpdActionRejected::mergedPatient((int) $patient->merged_into_id);
        }
        if ((int) $patient->branch_id !== $branchId) {
            throw OpdActionRejected::branchMismatch();
        }
    }

    private function assertNotAlreadyQueued(int $patientId, int $doctorId, string $day): void
    {
        $active = Encounter::acrossBranches()
            ->where('doctor_id', $doctorId)
            ->where('token_date', $this->clock->storedDate($day))
            ->where('patient_id', $patientId)
            ->whereIn('status', [EncounterStatus::Waiting->value, EncounterStatus::InConsult->value])
            ->value('id');

        if ($active !== null) {
            throw OpdActionRejected::alreadyQueued((int) $active);
        }
    }
}
