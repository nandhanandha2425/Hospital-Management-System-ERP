<?php

namespace App\Http\Requests\Scheduling;

use App\Enums\VisitType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAppointmentRequest extends FormRequest
{
    /** An ISO-8601 instant that carries its offset: "2026-12-16T09:15:00+05:30" or "...Z". */
    public const INSTANT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/';

    public function authorize(): bool
    {
        return true; // route middleware `can:appointments.create` + policy
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'patient_id' => ['required', 'integer', 'min:1'],
            'doctor_id' => ['required', 'integer', 'min:1'],
            'slot_start' => ['required', 'string', 'regex:'.self::INSTANT, 'date'],
            'visit_type' => ['required', Rule::enum(VisitType::class)],
            'allow_same_day_repeat' => ['sometimes', 'boolean'],
            // Short and non-clinical. Stored encrypted, never logged.
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function slotStart(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->validated('slot_start'))->utc();
    }

    public function visitType(): VisitType
    {
        return VisitType::from((string) $this->validated('visit_type'));
    }

    public function allowSameDayRepeat(): bool
    {
        return (bool) ($this->validated('allow_same_day_repeat') ?? false);
    }
}
