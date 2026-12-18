<?php

namespace App\Http\Requests\Pharmacy;

use Illuminate\Foundation\Http\FormRequest;

/** Shape only. Remaining quantity, stock and mapping are checked by DispensingService under the prescription lock. */
class DispenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:prescriptions.dispense` route middleware + DispensingPolicy in the controller and service
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'items.*.prescription_item_id' => ['required', 'integer', 'distinct'],
            'items.*.medicine_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:999'],
            'items.*.prescribed_quantity' => ['nullable', 'integer', 'min:1', 'max:999'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.*.quantity.max' => 'Enter at most 999.',
            'items.*.prescribed_quantity.max' => 'The prescribed total can be at most 999.',
        ];
    }
}
