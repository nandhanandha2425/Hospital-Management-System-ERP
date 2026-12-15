<?php

namespace App\Http\Requests\Opd;

use Illuminate\Foundation\Http\FormRequest;

/** Authorisation is the route's can:appointments.checkin plus the controller's branch-aware Gate. */
class WalkInRequest extends FormRequest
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
            'doctor_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
