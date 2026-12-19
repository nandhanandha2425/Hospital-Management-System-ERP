<?php

namespace App\Http\Requests\Inpatient;

use Illuminate\Foundation\Http\FormRequest;

/** Authorisation is the route's can:ipd.transfer plus the controller's branch-aware Gate. */
class TransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'bed_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'bed_id.required' => 'Choose the bed to move the patient to.',
            'reason.required' => 'Say why the patient is being moved.',
            'reason.min' => 'Write at least 5 characters for the reason.',
        ];
    }
}
