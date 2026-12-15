<?php

namespace App\Services\Patients;

use App\Models\Patient;
use App\Models\User;

/**
 * The response shapes of the patients module. Lists and pickers only ever
 * get a masked mobile; the full number is only on the detail view for users
 * who can edit patients. These arrays are HTTP payloads: never log them.
 */
class PatientPresenter
{
    /**
     * Contract for `GET /patients/search?q=` (other modules' pickers).
     *
     * @return array{id: int, uhid: string, name: string, gender: string, age: int|null, age_label: string, dob: string|null, mobile_masked: string}
     */
    public function searchItem(Patient $patient): array
    {
        return [
            'id' => (int) $patient->id,
            'uhid' => $patient->uhid,
            'name' => $patient->name,
            'gender' => $patient->gender->value,
            'age' => PatientAge::years($patient->dob, $patient->age_years_approx, $patient->created_at),
            'age_label' => $this->ageLabel($patient),
            'dob' => $patient->dob?->format('Y-m-d'),
            'mobile_masked' => MobileNumber::mask($patient->mobile),
        ];
    }

    /**
     * `PatientSummary` from resources/js/types/hms.ts (reception page).
     *
     * @return array<string, mixed>
     */
    public function summary(Patient $patient): array
    {
        $lastVisit = $patient->getAttribute('encounters_max_token_date');

        return [
            'id' => (string) $patient->id,
            'uhid' => $patient->uhid,
            'full_name' => $patient->name,
            'sex' => $patient->gender->value,
            'age_label' => $this->ageLabel($patient),
            'dob' => $patient->dob?->format('Y-m-d'),
            'dob_is_approximate' => $patient->dob === null,
            'mobile_masked' => MobileNumber::mask($patient->mobile),
            'last_visit_on' => $lastVisit ? substr((string) $lastVisit, 0, 10) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function match(DuplicateMatch $match): array
    {
        return $this->summary($match->patient) + [
            'tier' => $match->tier,
            'reasons' => $match->reasons,
            'matched_on' => $match->matchedOn(),
        ];
    }

    /**
     * Detail view. Full mobile, guardian and ABHA only for users who can edit
     * patients (reception); clinical and lab staff get the masked number.
     *
     * @return array<string, mixed>
     */
    public function detail(Patient $patient, User $viewer): array
    {
        $full = $viewer->can('update', $patient);

        return $this->summary($patient) + [
            'age_years' => PatientAge::years($patient->dob, $patient->age_years_approx, $patient->created_at),
            'mobile' => $full ? $patient->mobile : null,
            'guardian_name' => $full ? $patient->guardian_name : null,
            'guardian_relation' => $full ? $patient->guardian_relation : null,
            'abha_id' => $full ? $patient->abha_id : null,
            'duplicate_of_patient_id' => $patient->duplicate_of_patient_id,
            'merged_into_id' => $patient->merged_into_id,
            'registered_at' => $patient->created_at?->toIso8601String(),
            'can_edit' => $full,
            'can_merge' => $viewer->can('merge', $patient),
        ];
    }

    private function ageLabel(Patient $patient): string
    {
        return PatientAge::label($patient->dob, $patient->age_years_approx, $patient->created_at);
    }
}
