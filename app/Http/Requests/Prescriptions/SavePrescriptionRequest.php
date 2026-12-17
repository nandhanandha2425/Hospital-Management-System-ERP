<?php

namespace App\Http\Requests\Prescriptions;

use Illuminate\Foundation\Http\FormRequest;

class SavePrescriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'advice' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*' => ['required', 'array:medicine_id,medicine_name,strength,form,dose,frequency,duration_days,route,instructions'],
            'items.*.medicine_id' => ['nullable', 'integer'],
            'items.*.medicine_name' => ['required_without:items.*.medicine_id', 'nullable', 'string', 'max:150'],
            'items.*.strength' => ['nullable', 'string', 'max:50'],
            'items.*.form' => ['nullable', 'string', 'max:30'],
            'items.*.dose' => ['required', 'string', 'max:50'],
            'items.*.frequency' => ['required', 'string', 'max:50'],
            'items.*.duration_days' => ['required', 'integer', 'between:1,365'],
            'items.*.route' => ['required', 'string', 'max:30'],
            'items.*.instructions' => ['nullable', 'string', 'max:255'],
        ];
    }
}
