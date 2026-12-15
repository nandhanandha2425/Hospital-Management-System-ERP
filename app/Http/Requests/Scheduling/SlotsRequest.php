<?php

namespace App\Http\Requests\Scheduling;

use Illuminate\Foundation\Http\FormRequest;

class SlotsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route middleware `can:appointments.view`
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'doctor_id' => ['required', 'integer', 'min:1'],
            'patient_id' => ['nullable', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
