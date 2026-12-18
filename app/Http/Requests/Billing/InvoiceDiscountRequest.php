<?php

namespace App\Http\Requests\Billing;

use App\Services\Billing\Money;
use Illuminate\Foundation\Http\FormRequest;

/** Discount in rupees; any discount above zero needs a reason (checked again in InvoiceService). */
class InvoiceDiscountRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'discount' => ['required', 'string', 'regex:'.Money::RUPEE_PATTERN],
            'discount_reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return ['discount.regex' => 'Enter the discount in rupees, for example 100 or 99.50.'];
    }

    public function discountPaise(): int
    {
        return Money::rupeesToPaise($this->validated('discount'));
    }
}
