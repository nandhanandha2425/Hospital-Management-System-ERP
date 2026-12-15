<?php

namespace App\Http\Requests\Consultations;

use Illuminate\Foundation\Http\FormRequest;

class StoreAddendumRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('addAddendum', $this->route('consultation')) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['text' => ['required', 'string', 'min:5', 'max:10000']];
    }
}
