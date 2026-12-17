<?php

namespace App\Http\Requests\Lab;

use App\Models\LabResult;
use Illuminate\Foundation\Http\FormRequest;

/** Enter a result. Only `value` and `comment` are read: flag, unit and range come from the catalogue. */
class ResultStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('enter', [LabResult::class, $this->route('item')]) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'value' => ['required', 'string', 'max:100'],
            'comment' => ['nullable', 'string', 'max:500'],
        ];
    }
}
