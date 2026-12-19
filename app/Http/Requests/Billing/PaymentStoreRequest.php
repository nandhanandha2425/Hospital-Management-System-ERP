<?php

namespace App\Http\Requests\Billing;

use App\Enums\PaymentMethod;
use App\Services\Billing\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Amount in rupees (strict), method, and a reference for card/UPI (PaymentService re-checks both). */
class PaymentStoreRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'amount' => ['required', 'string', 'regex:'.Money::RUPEE_PATTERN],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'method' => ['required', 'string', Rule::enum(PaymentMethod::class)],
            'reference' => ['nullable', 'string', 'max:100', Rule::requiredIf(fn () => in_array($this->input('method'), [PaymentMethod::Card->value, PaymentMethod::Upi->value], true))],
        ];
    }

    public function messages(): array
    {
        return [
            'amount.regex' => 'Enter the amount in rupees, for example 500 or 499.50.',
            'reference.required' => 'Enter the card slip or UPI transaction reference.',
        ];
    }

    public function amountPaise(): int
    {
        return Money::rupeesToPaise($this->validated('amount'));
    }

    public function paymentMethod(): PaymentMethod
    {
        return PaymentMethod::from($this->validated('method'));
    }
}
