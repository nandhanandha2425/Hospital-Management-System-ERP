<?php

namespace App\Http\Requests\Scheduling;

use Illuminate\Foundation\Http\FormRequest;

class CancelAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route middleware `can:appointments.cancel` + policy
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            // Short, non-clinical reason. It is stored in the audit trail.
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }
}
