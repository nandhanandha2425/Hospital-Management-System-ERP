<?php

namespace App\Http\Requests\Billing;

use App\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Approve a refund. The approver is the signed-in user; `decided_by`,
 * `requested_by`, `status` or `amount_paise` in the body are ignored.
 */
class RefundApproveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('approve', $this->route('refund')) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'refund_method' => ['required', 'string', Rule::enum(PaymentMethod::class)],
            'decision_note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
