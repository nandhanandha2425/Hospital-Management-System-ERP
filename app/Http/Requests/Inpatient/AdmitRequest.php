<?php

namespace App\Http\Requests\Inpatient;

use Illuminate\Foundation\Http\FormRequest;

/** Authorisation is the route's can:ipd.admit plus the controller's branch-aware Gate. */
class AdmitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'patient_id' => ['required', 'integer', 'min:1'],
            'bed_id' => ['required', 'integer', 'min:1'],
            'attending_doctor_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'bed_id.required' => 'Choose a bed.',
            'patient_id.required' => 'Select the patient to admit.',
            'reason.required' => 'Say why the patient is being admitted.',
            'reason.min' => 'Write at least 5 characters for the reason.',
        ];
    }
}
