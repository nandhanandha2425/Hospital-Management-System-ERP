<?php

namespace App\Http\Requests\Billing;

use App\Models\Refund;
use App\Services\Billing\RefundService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Request a refund against the payment in the URL. Only `amount_paise` and
 * `reason` are read: the requester, invoice, branch and status come from the
 * signed-in user and the stored payment (fields like `requested_by` are ignored).
 */
class RefundStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('request', [Refund::class, $this->route('payment')]) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'amount_paise' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'reason' => ['required', 'string', 'min:'.RefundService::MIN_REASON, 'max:255'],
        ];
    }
}
