<?php

namespace App\Http\Requests\Billing;

use App\Services\Billing\Money;
use Illuminate\Foundation\Http\FormRequest;

/** A hand-entered `other` line. The unit price is typed in rupees ("250" or "250.50") and converted to paise. */
class InvoiceLineRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'description' => ['required', 'string', 'max:200'],
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'unit_price' => ['required', 'string', 'regex:'.Money::RUPEE_PATTERN],
        ];
    }

    public function messages(): array
    {
        return ['unit_price.regex' => 'Enter the price in rupees, for example 250 or 250.50.'];
    }

    public function unitPricePaise(): int
    {
        return Money::rupeesToPaise($this->validated('unit_price'));
    }
}
