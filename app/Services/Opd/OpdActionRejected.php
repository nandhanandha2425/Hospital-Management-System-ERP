<?php

namespace App\Services\Opd;

use DomainException;

/**
 * A business rule refused a check-in or queue action. Controllers turn it
 * into a 422 validation error on `$field`. Messages never contain patient
 * data (IDs at most), because they may reach logs.
 */
class OpdActionRejected extends DomainException
{
    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly string $field = 'opd',
        public readonly ?int $survivorPatientId = null,
    ) {
        parent::__construct($message);
    }

    public static function appointmentNotBooked(string $status): self
    {
        return new self("Only a booked appointment can be checked in (this one is {$status}).", 'appointment_not_booked', 'appointment_id');
    }

    public static function notToday(): self
    {
        return new self('Check-in is only possible on the day of the appointment.', 'not_today', 'appointment_id');
    }

    public static function tooEarly(int $minutes): self
    {
        return new self("Check-in opens {$minutes} minutes before the appointment time.", 'too_early', 'appointment_id');
    }

    public static function mergedPatient(int $survivorId): self
    {
        return new self("This patient record was merged into record #{$survivorId}. Use that record.", 'patient_merged', 'patient_id', $survivorId);
    }

    public static function branchMismatch(): self
    {
        return new self('The patient is registered at another branch.', 'branch_mismatch', 'patient_id');
    }

    public static function alreadyQueued(int $encounterId): self
    {
        return new self("The patient is already in this doctor's queue today (encounter #{$encounterId}).", 'already_queued', 'patient_id');
    }

    public static function notADoctor(): self
    {
        return new self('The selected user is not an active doctor at this branch.', 'not_a_doctor', 'doctor_id');
    }

    public static function notWaiting(): self
    {
        return new self('Only a waiting patient can be moved in the queue.', 'not_waiting', 'encounter_id');
    }

    public static function cannotMove(string $direction): self
    {
        return new self("The patient cannot move {$direction} any further.", 'cannot_move', 'direction');
    }

    public static function reasonRequired(): self
    {
        return new self('A reason is required.', 'reason_required', 'reason');
    }
}
