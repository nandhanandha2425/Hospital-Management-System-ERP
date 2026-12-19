<?php

namespace App\Http\Requests\Inpatient;

use Illuminate\Foundation\Http\FormRequest;

/** Authorisation is the route's can:ipd.discharge plus the controller's branch-aware Gate. */
class DischargeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'note.required' => 'Write a short discharge note.',
            'note.min' => 'Write at least 5 characters for the discharge note.',
        ];
    }
}
