<?php

namespace App\Http\Requests\Consultations;

use App\Models\Consultation;
use Illuminate\Foundation\Http\FormRequest;

class OpenConsultationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('open', [Consultation::class, $this->route('encounter')]) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        // Optional justification only; keep it short and non-clinical.
        return ['reason' => ['nullable', 'string', 'max:500']];
    }
}
