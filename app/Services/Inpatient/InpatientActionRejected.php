<?php

namespace App\Services\Inpatient;

use DomainException;

/**
 * A business rule refused an admission, transfer or discharge. Controllers turn
 * it into a 422 on `$field`. Messages never contain patient data (IDs at most),
 * because they may reach logs.
 */
class InpatientActionRejected extends DomainException
{
    public function __construct(string $message, public readonly string $reason, public readonly string $field = 'inpatient')
    {
        parent::__construct($message);
    }

    public static function bedNotFound(): self
    {
        return new self('Choose a bed from the list.', 'bed_not_found', 'bed_id');
    }

    public static function bedTaken(): self
    {
        return new self('That bed was just taken by another patient. Choose a different bed.', 'bed_occupied', 'bed_id');
    }

    public static function bedOutOfService(): self
    {
        return new self('That bed is out of service. Choose a different bed.', 'bed_out_of_service', 'bed_id');
    }

    public static function bedOtherBranch(): self
    {
        return new self('That bed belongs to another branch.', 'bed_other_branch', 'bed_id');
    }

    public static function sameBed(): self
    {
        return new self('The patient is already in that bed. Choose a different bed.', 'same_bed', 'bed_id');
    }

    public static function alreadyAdmitted(int $admissionId): self
    {
        return new self("This patient is already admitted (admission #{$admissionId}). Open that admission instead.", 'already_admitted', 'patient_id');
    }

    public static function mergedPatient(int $survivorId): self
    {
        return new self("This patient record was merged into record #{$survivorId}. Use that record.", 'patient_merged', 'patient_id');
    }

    public static function patientOtherBranch(): self
    {
        return new self('This patient belongs to another branch.', 'patient_other_branch', 'patient_id');
    }

    public static function notADoctor(): self
    {
        return new self('Choose an active doctor of this branch.', 'not_a_doctor', 'attending_doctor_id');
    }

    public static function notAdmitted(): self
    {
        return new self('This patient is no longer admitted: the admission was already discharged.', 'not_admitted', 'admission');
    }

    public static function noCurrentBed(int $admissionId): self
    {
        return new self("Admission #{$admissionId} has no bed on record. Ask an administrator to check it.", 'no_current_bed', 'admission');
    }
}
