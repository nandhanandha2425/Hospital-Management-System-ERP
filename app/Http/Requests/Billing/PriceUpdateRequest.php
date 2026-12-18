<?php

namespace App\Http\Requests\Billing;

use App\Enums\ServicePriceKind;
use App\Services\Billing\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One price row (admin). PriceListService checks the doctor / lab test belongs to the branch. */
class PriceUpdateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::enum(ServicePriceKind::class)],
            'ref_id' => ['nullable', 'integer', 'min:1'],
            'id' => ['nullable', 'integer', 'min:1'],
            'label' => ['nullable', 'string', 'max:150'],
            'price' => ['required', 'string', 'regex:'.Money::RUPEE_PATTERN],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['price.regex' => 'Enter the price in rupees, for example 300 or 299.50.'];
    }

    /** @return array{kind: string, ref_id: int|null, id: int|null, label: string|null, price_paise: int, is_active: bool} */
    public function priceData(): array
    {
        return [
            'kind' => $this->validated('kind'),
            'ref_id' => $this->validated('ref_id'),
            'id' => $this->validated('id'),
            'label' => $this->validated('label'),
            'price_paise' => Money::rupeesToPaise($this->validated('price')),
            'is_active' => $this->boolean('is_active', true),
        ];
    }
}
