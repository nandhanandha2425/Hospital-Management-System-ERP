<?php

namespace App\Services\Patients;

use Illuminate\Validation\ValidationException;

/**
 * What the user decided after being shown duplicate matches.
 *
 * - `use_existing`: do not create anything, return the chosen existing patient
 *   (must be one of the current matches). Audited `patient.duplicate_reused`.
 * - `override`: create a new record anyway. Needs a reason of at least 10
 *   characters; the new row gets `dedup_key = null`, `duplicate_of_patient_id`
 *   and the reason. Audited `patient.duplicate_override` with the reason.
 */
final class DuplicateDecision
{
    public const USE_EXISTING = 'use_existing';

    public const OVERRIDE = 'override';

    public const MIN_REASON_LENGTH = 10;

    private function __construct(
        public readonly string $type,
        public readonly ?int $patientId,
        public readonly ?string $reason,
    ) {}

    public static function useExisting(int $patientId): self
    {
        return new self(self::USE_EXISTING, $patientId, null);
    }

    public static function override(string $reason, ?int $duplicateOfPatientId = null): self
    {
        return new self(self::OVERRIDE, $duplicateOfPatientId, trim($reason));
    }

    /**
     * Build from request input (`duplicate_decision`, `duplicate_of_patient_id`,
     * `duplicate_override_reason`). Returns null when no decision was given. The
     * reception page sends no decision type, only a reason when it overrides.
     *
     * @throws ValidationException
     */
    public static function fromInput(mixed $type, mixed $patientId, mixed $reason): ?self
    {
        $patientId = is_numeric($patientId) ? (int) $patientId : null;
        $reason = is_string($reason) ? trim($reason) : null;
        $type = is_string($type) ? trim($type) : null;

        if ($type === null || $type === '') {
            return $reason !== null && $reason !== '' ? self::override($reason, $patientId) : null;
        }

        return match ($type) {
            self::USE_EXISTING => $patientId !== null
                ? self::useExisting($patientId)
                : throw ValidationException::withMessages(['duplicate_of_patient_id' => 'Choose the existing patient to use.']),
            self::OVERRIDE => self::override((string) $reason, $patientId),
            default => throw ValidationException::withMessages(['duplicate_decision' => 'Unknown duplicate decision.']),
        };
    }

    public function isOverride(): bool
    {
        return $this->type === self::OVERRIDE;
    }

    public function hasValidReason(): bool
    {
        return $this->reason !== null && mb_strlen($this->reason) >= self::MIN_REASON_LENGTH;
    }
}
