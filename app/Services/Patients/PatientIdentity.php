<?php

namespace App\Services\Patients;

use Carbon\CarbonImmutable;

/**
 * The identity fields the duplicate detector compares, already normalized.
 */
final class PatientIdentity
{
    public function __construct(
        public readonly int $branchId,
        public readonly string $nameNormalized,
        public readonly string $namePhonetic,
        public readonly ?CarbonImmutable $dob,
        public readonly ?int $ageYears,
        public readonly string $gender,
        public readonly ?string $mobile,
    ) {}

    /** sha256(branch|name_normalized|dob|gender|mobile); null when the DOB is unknown. */
    public function dedupKey(): ?string
    {
        if ($this->dob === null || $this->mobile === null) {
            return null;
        }

        return hash('sha256', implode('|', [
            $this->branchId,
            $this->nameNormalized,
            $this->dob->format('Y-m-d'),
            $this->gender,
            $this->mobile,
        ]));
    }
}
