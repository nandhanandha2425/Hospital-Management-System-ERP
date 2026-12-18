<?php

namespace App\Http\Requests\Pharmacy;

use App\Services\Pharmacy\RupeesToPaise;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `unit_price` is rupees typed by staff, a string with at most 2 decimals (no floats, no exponents).
 * The controller converts it to paise with RupeesToPaise.
 */
class ReceiveBatchRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'medicine_id' => ['required', 'integer', 'min:1'],
            'batch_no' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-_\/\.]*$/'],
            'expiry_date' => ['required', 'date_format:Y-m-d'],
            'unit_price' => ['required', 'string', 'regex:'.RupeesToPaise::PATTERN, fn ($a, $v, $fail) => ($v !== '' && RupeesToPaise::isValid($v) && RupeesToPaise::convert($v) < 1) ? $fail('The unit price must be at least 0.01.') : null],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'supplier_name' => ['nullable', 'string', 'max:150'],
        ];
    }

    public function messages(): array
    {
        return [
            'unit_price.regex' => 'Enter the price in rupees with at most 2 decimals, for example 12.50.',
            'batch_no.regex' => 'Batch number may use letters, digits, - _ / . only.',
        ];
    }
}
