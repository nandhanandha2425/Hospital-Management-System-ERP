<?php

namespace App\Services\Consultations;

use App\Models\Patient;
use App\Models\User;
use App\Models\Vital;
use App\Services\Vitals\VitalsService;
use Carbon\CarbonInterface;

/**
 * Shapes records into the props the HMS pages expect (docs/ui-contract.md).
 * Ids are opaque strings; timestamps are ISO-8601 with an offset.
 */
final class ClinicalPresenter
{
    public static function iso(?CarbonInterface $time): ?string
    {
        return $time?->toIso8601String();
    }

    public static function tokenLabel(int $tokenNo): string
    {
        return sprintf('T-%02d', $tokenNo);
    }

    /** @return array{id: string, uhid: string, full_name: string, sex: string, age_label: string} */
    public static function patientBrief(Patient $patient): array
    {
        return [
            'id' => (string) $patient->id,
            'uhid' => $patient->uhid,
            'full_name' => $patient->name,
            'sex' => $patient->gender->value,
            'age_label' => self::ageLabel($patient),
        ];
    }

    public static function ageLabel(Patient $patient): string
    {
        if ($patient->dob === null) {
            return $patient->age_years_approx !== null ? '~'.$patient->age_years_approx.' y' : 'Age unknown';
        }

        $years = (int) $patient->dob->diffInYears(now());

        return $years >= 1 ? $years.' y' : ((int) $patient->dob->diffInMonths(now())).' m';
    }

    /** Which front-line role the user entered the reading as. */
    public static function staffRole(User $user): string
    {
        foreach (['nurse', 'receptionist', 'doctor'] as $role) {
            if ($user->hasRole($role)) {
                return $role;
            }
        }

        return 'nurse';
    }

    /**
     * @return array<string, mixed>
     */
    public static function vital(Vital $vital, ?User $viewer = null): array
    {
        $record = [
            'id' => (string) $vital->id,
            'recorded_at' => self::iso($vital->recorded_at),
            'entered_by' => [
                'name' => $vital->recorder->name,
                'role' => self::staffRole($vital->recorder),
            ],
            'systolic' => $vital->bp_systolic,
            'diastolic' => $vital->bp_diastolic,
            'pulse' => $vital->pulse,
            'temperature_c' => $vital->temperature_c === null ? null : (float) $vital->temperature_c,
            'weight_kg' => $vital->weight_kg === null ? null : (float) $vital->weight_kg,
            'height_cm' => $vital->height_cm === null ? null : (float) $vital->height_cm,
            'spo2' => $vital->spo2,
        ];

        if ($viewer !== null) {
            $service = app(VitalsService::class);
            $editable = $viewer->hasPermission('vitals.edit') && $service->canEditInPlace($vital, $viewer);
            $record['editable_in_place'] = $editable;
            $record['edit_until'] = $editable ? self::iso($service->editDeadline($vital)) : null;
        }

        return $record;
    }
}
