<?php

namespace App\Services\Vitals;

use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Validator;

/**
 * Server-side range rules for ADULT vital signs. One place, used by the form
 * requests and by VitalsService, so the rules cannot be bypassed by calling
 * the service directly.
 *
 * Field names are the ones the UI posts; `systolic` and `diastolic` are
 * stored in `bp_systolic` / `bp_diastolic`.
 */
final class VitalsValidator
{
    /** @var list<string> */
    public const FIELDS = ['systolic', 'diastolic', 'pulse', 'temperature_c', 'weight_kg', 'height_cm', 'spo2'];

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'systolic' => ['nullable', 'integer', 'between:50,260'],
            'diastolic' => ['nullable', 'integer', 'between:30,160'],
            'pulse' => ['nullable', 'integer', 'between:20,250'],
            'temperature_c' => ['nullable', 'numeric', 'between:30,45', 'decimal:0,1'],
            'weight_kg' => ['nullable', 'numeric', 'between:0.3,400', 'decimal:0,2'],
            'height_cm' => ['nullable', 'numeric', 'between:30,250', 'decimal:0,1'],
            'spo2' => ['nullable', 'integer', 'between:50,100'],
        ];
    }

    /** Cross-field rules: at least one reading, BP as a pair, systolic above diastolic. */
    public static function crossChecks(Validator $validator): void
    {
        $data = $validator->getData();
        $present = fn (string $key) => isset($data[$key]) && $data[$key] !== '';
        $failed = fn (string $key) => $validator->errors()->has($key);

        if (! array_filter(self::FIELDS, $present)) {
            $validator->errors()->add('vitals', 'Enter at least one reading.');

            return;
        }

        if ($present('systolic') xor $present('diastolic')) {
            $missing = $present('systolic') ? 'diastolic' : 'systolic';
            $validator->errors()->add($missing, 'Enter both systolic and diastolic, or leave both blank.');

            return;
        }

        if ($present('systolic') && ! $failed('systolic') && ! $failed('diastolic')
            && (float) $data['systolic'] <= (float) $data['diastolic']) {
            $validator->errors()->add('diastolic', 'Diastolic must be lower than systolic.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, int|float|string|null> every field, null when not given
     */
    public static function validate(array $data): array
    {
        $validator = ValidatorFacade::make(array_intersect_key($data, array_flip(self::FIELDS)), self::rules());
        $validator->after(self::crossChecks(...));
        $validated = $validator->validate();

        $clean = [];
        foreach (self::FIELDS as $field) {
            $clean[$field] = $validated[$field] ?? null;
        }

        return $clean;
    }
}
