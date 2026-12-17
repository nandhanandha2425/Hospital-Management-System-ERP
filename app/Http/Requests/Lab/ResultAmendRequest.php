<?php

namespace App\Http\Requests\Lab;

use App\Models\LabResult;
use App\Services\Lab\ResultService;
use Illuminate\Foundation\Http\FormRequest;

/** Correct an approved result: a new version with a required reason. */
class ResultAmendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('amend', [LabResult::class, $this->route('item')]) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'value' => ['required', 'string', 'max:100'],
            'comment' => ['nullable', 'string', 'max:500'],
            'amend_reason' => ['required', 'string', 'min:'.ResultService::MIN_REASON, 'max:255'],
        ];
    }
}
