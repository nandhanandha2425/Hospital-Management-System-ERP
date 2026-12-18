<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

/** Open a draft for an encounter, optionally with chosen proposed lines (all proposals when `sources` is absent). */
class InvoiceStoreRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'encounter_id' => ['required', 'integer', 'min:1'],
            'sources' => ['sometimes', 'array', 'max:200'],
            'sources.*' => ['string', 'max:60', 'regex:/^[a-z_]+:\d{1,18}\z/'],
        ];
    }

    /** @return list<string>|null */
    public function sourceKeys(): ?array
    {
        return $this->has('sources') ? array_values($this->validated('sources', [])) : null;
    }
}
