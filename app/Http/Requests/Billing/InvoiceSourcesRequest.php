<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

/** Add proposed lines (`encounter:5`, `lab_order_item:9`, `dispensing_item:3`) to a draft. */
class InvoiceSourcesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'sources' => ['required', 'array', 'min:1', 'max:200'],
            'sources.*' => ['required', 'string', 'max:60', 'regex:/^[a-z_]+:\d{1,18}\z/'],
        ];
    }

    public function messages(): array
    {
        return ['sources.required' => 'Choose at least one line to add.', 'sources.min' => 'Choose at least one line to add.'];
    }

    /** @return list<string> */
    public function sourceKeys(): array
    {
        return array_values($this->validated('sources'));
    }
}
