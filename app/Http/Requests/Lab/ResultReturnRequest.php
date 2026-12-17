<?php

namespace App\Http\Requests\Lab;

use App\Services\Lab\ResultService;
use Illuminate\Foundation\Http\FormRequest;

/** Send a result back to the bench with a required reason (process text, audited). */
class ResultReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('return', $this->route('result')) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:'.ResultService::MIN_REASON, 'max:255']];
    }
}
