<?php

namespace App\Http\Requests\Consultations;

use App\Models\Consultation;
use Illuminate\Foundation\Http\FormRequest;

class PastVisitsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewHistory', [Consultation::class, $this->route('patient')]) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        // Required (min 10) only for break-glass; the PastVisits service enforces that.
        return ['reason' => ['nullable', 'string', 'max:500']];
    }
}
