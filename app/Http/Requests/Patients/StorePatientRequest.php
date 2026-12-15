<?php

namespace App\Http\Requests\Patients;

use App\Models\Patient;
use App\Services\Patients\PatientRegistrationService;

/** POST /patients. The service re-validates: it is the authority. */
class StorePatientRequest extends PatientDataRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Patient::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [...PatientRegistrationService::rules(), ...$this->decisionRules()];
    }
}
