<?php

namespace App\Http\Requests\Scheduling;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/** Create / update of one weekly window. Times are hospital wall-clock "HH:MM". */
class DoctorScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route middleware `can:users.manage` + policy
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            // The doctor of an existing schedule cannot be changed.
            'doctor_id' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'integer', 'min:1'],
            'weekday' => ['required', 'integer', 'between:0,6'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'slot_minutes' => ['required', 'integer', 'between:5,120'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['start_time', 'end_time', 'slot_minutes'])) {
                    return;
                }

                $minutes = $this->minutes((string) $this->input('end_time')) - $this->minutes((string) $this->input('start_time'));

                if ($minutes % (int) $this->input('slot_minutes') !== 0) {
                    $validator->errors()->add('slot_minutes', 'The window must divide evenly into slots of this length.');
                }
            },
        ];
    }

    private function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }
}
