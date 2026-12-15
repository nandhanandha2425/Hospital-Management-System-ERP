<?php

namespace App\Http\Requests\Scheduling;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class RescheduleAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route middleware `can:appointments.edit` + policy
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'slot_start' => ['required', 'string', 'regex:'.StoreAppointmentRequest::INSTANT, 'date'],
            'doctor_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'allow_same_day_repeat' => ['sometimes', 'boolean'],
        ];
    }

    public function slotStart(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->validated('slot_start'))->utc();
    }

    public function allowSameDayRepeat(): bool
    {
        return (bool) ($this->validated('allow_same_day_repeat') ?? false);
    }
}
