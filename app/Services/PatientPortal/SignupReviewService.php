<?php

namespace App\Services\PatientPortal;

use App\Enums\PatientLinkStatus;
use App\Models\Patient;
use App\Models\PatientAccountLink;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\DuplicateDecision;
use App\Services\Patients\DuplicateDetector;
use App\Services\Patients\PatientRegistrationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reception's decisions on online sign-ups that resembled an existing record.
 * Only a receptionist of the sign-up's branch (`patients.portal.verify`) decides,
 * after confirming the person's identity (for example by phone or at the desk):
 *
 * - link: it IS that existing patient: the account now sees that record;
 * - new record: it is a different person: a new record and UHID is created,
 *   marked as resembling the match, with the reason;
 * - reject: identity could not be confirmed: nothing is linked.
 *
 * Every decision is audited with the reviewer and the IDs. A new record and a
 * rejection also need a reason (at least MIN_REASON characters), as at the desk,
 * where picking the existing record needs none.
 */
final class SignupReviewService
{
    public const MIN_REASON = 10;

    public function __construct(
        private readonly PatientRegistrationService $registration,
        private readonly DuplicateDetector $detector,
        private readonly AuditLogger $audit,
    ) {}

    /** Existing records the sign-up resembled (merged ones followed to the surviving record). @return list<Patient> */
    public function candidates(PatientAccountLink $link): array
    {
        $patients = [];
        foreach ($link->candidate_patient_ids ?? [] as $id) {
            $patient = Patient::acrossBranches()->where('branch_id', $link->branch_id)->find((int) $id);
            $survivor = $patient !== null ? ($this->detector->survivor($patient) ?? $patient) : null;
            if ($survivor !== null && (int) $survivor->branch_id === (int) $link->branch_id) {
                $patients[(int) $survivor->id] = $survivor;
            }
        }

        return array_values($patients);
    }

    /** @throws ValidationException|AuthorizationException */
    public function linkExisting(User $by, PatientAccountLink $link, int $patientId): PatientAccountLink
    {
        $this->authorize($by, $link);

        try {
            return DB::transaction(function () use ($by, $link, $patientId): PatientAccountLink {
                $locked = $this->lockPending($link);

                $allowed = array_map(fn (Patient $p) => (int) $p->id, $this->candidates($locked));
                if (! in_array($patientId, $allowed, true)) {
                    throw ValidationException::withMessages(['patient_id' => 'Choose one of the records listed for this sign-up.']);
                }

                if (PatientAccountLink::acrossBranches()->where('patient_id', $patientId)->exists()) {
                    throw ValidationException::withMessages(['patient_id' => 'That record is already connected to another online account. Ask the patient to call the hospital.']);
                }

                $locked->forceFill([
                    'status' => PatientLinkStatus::Active,
                    'patient_id' => $patientId,
                    'outcome' => PatientAccountLink::OUTCOME_LINKED_EXISTING,
                    'reviewed_by' => $by->id,
                    'reviewed_at' => now(),
                ])->save();

                $this->audit->record('patient_portal.link_approved', $locked, metadata: [
                    'patient_account_id' => (int) $locked->patient_account_id,
                    'patient_id' => $patientId,
                    'outcome' => PatientAccountLink::OUTCOME_LINKED_EXISTING,
                ], userId: $by->id);

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['patient_id' => 'That record is already connected to another online account. Ask the patient to call the hospital.']);
        }
    }

    /** @throws ValidationException|AuthorizationException */
    public function createNewRecord(User $by, PatientAccountLink $link, string $reason): PatientAccountLink
    {
        $this->authorize($by, $link);
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($by, $link, $reason): PatientAccountLink {
            $locked = $this->lockPending($link);
            $account = $locked->account()->firstOrFail();
            $closest = $this->candidates($locked)[0] ?? null;

            $patient = $this->registration->register([
                'name' => $account->name,
                'gender' => $account->gender->value,
                'dob' => $account->dob->format('Y-m-d'),
                'mobile' => $account->mobile,
                'branch_id' => $locked->branch_id,
            ], $by, DuplicateDecision::override($reason, $closest?->id));

            $locked->forceFill([
                'status' => PatientLinkStatus::Active,
                'patient_id' => $patient->id,
                'outcome' => PatientAccountLink::OUTCOME_NEW_RECORD_BY_RECEPTION,
                'reviewed_by' => $by->id,
                'reviewed_at' => now(),
            ])->save();

            $this->audit->record('patient_portal.link_approved', $locked, $reason, [
                'patient_account_id' => (int) $locked->patient_account_id,
                'patient_id' => (int) $patient->id,
                'outcome' => PatientAccountLink::OUTCOME_NEW_RECORD_BY_RECEPTION,
            ], $by->id);

            return $locked;
        });
    }

    /** @throws ValidationException|AuthorizationException */
    public function reject(User $by, PatientAccountLink $link, string $reason): PatientAccountLink
    {
        $this->authorize($by, $link);
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($by, $link, $reason): PatientAccountLink {
            $locked = $this->lockPending($link);
            $locked->forceFill([
                'status' => PatientLinkStatus::Rejected,
                'outcome' => PatientAccountLink::OUTCOME_REJECTED,
                'reviewed_by' => $by->id,
                'reviewed_at' => now(),
            ])->save();

            $this->audit->record('patient_portal.link_rejected', $locked, $reason, [
                'patient_account_id' => (int) $locked->patient_account_id,
            ], $by->id);

            return $locked;
        });
    }

    private function authorize(User $by, PatientAccountLink $link): void
    {
        if (! $by->hasPermission('patients.portal.verify') || ! $by->belongsToBranch((int) $link->branch_id)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    private function lockPending(PatientAccountLink $link): PatientAccountLink
    {
        $locked = PatientAccountLink::acrossBranches()->lockForUpdate()->findOrFail($link->id);
        if (! $locked->isPending()) {
            throw ValidationException::withMessages(['link' => 'This sign-up was already decided. Reload the page.']);
        }

        return $locked;
    }

    private function reason(string $reason): string
    {
        $reason = trim((string) preg_replace('/\s+/', ' ', $reason));
        if (mb_strlen($reason) < self::MIN_REASON) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of at least '.self::MIN_REASON.' characters.']);
        }

        return mb_substr($reason, 0, 255);
    }
}
