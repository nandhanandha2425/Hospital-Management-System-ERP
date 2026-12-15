<?php

namespace App\Http\Requests\Consultations;

use Illuminate\Foundation\Http\FormRequest;

class SaveDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('consultation')) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'version' => ['required', 'string', 'max:64'],
            'chief_complaint' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'clinical_notes' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'diagnosis' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
