<?php

namespace App\Http\Requests\Billing;

use App\Services\Billing\RefundService;
use Illuminate\Foundation\Http\FormRequest;

/** Reject a refund with a required note (process text, audited). The decider is the signed-in user. */
class RefundRejectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('reject', $this->route('refund')) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['decision_note' => ['required', 'string', 'min:'.RefundService::MIN_REASON, 'max:255']];
    }
}
