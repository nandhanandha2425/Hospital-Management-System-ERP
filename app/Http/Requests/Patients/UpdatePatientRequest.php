<?php

namespace App\Http\Requests\Patients;

use App\Models\Patient;
use App\Services\Patients\PatientRegistrationService;

/** PUT /patients/{patient}: partial updates; absent fields keep their value. */
class UpdatePatientRequest extends PatientDataRequest
{
    public function authorize(): bool
    {
        $patient = $this->route('patient');

        return $patient instanceof Patient && ($this->user()?->can('update', $patient) ?? false);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [];
        foreach (PatientRegistrationService::rules() as $field => $fieldRules) {
            // required_without only makes sense on the merged record, which the service validates.
            $rules[$field] = ['sometimes', ...array_values(array_filter(
                $fieldRules,
                fn ($r) => ! is_string($r) || ! str_starts_with($r, 'required'),
            ))];
        }
        $rules['name'][] = 'filled';
        $rules['gender'][] = 'filled';
        $rules['mobile'][] = 'filled';

        return [...$rules, ...$this->decisionRules()];
    }
}
