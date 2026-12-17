<?php

namespace App\Http\Requests\Lab;

use App\Enums\LabPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLabOrderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'test_ids' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'test_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'priority' => ['required', Rule::enum(LabPriority::class)],
            'clinical_note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
