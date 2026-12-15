<?php

namespace App\Http\Requests\Opd;

use Illuminate\Foundation\Http\FormRequest;

/** A short, non-clinical reason is required (stored on the encounter and audited). */
class CancelEncounterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ];
    }
}
