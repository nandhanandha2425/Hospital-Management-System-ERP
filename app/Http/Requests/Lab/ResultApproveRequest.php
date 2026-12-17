<?php

namespace App\Http\Requests\Lab;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Approve a result. Takes NO input: the approver is the signed-in user, and
 * anything in the body (for example `approved_by`) is ignored.
 */
class ResultApproveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('approve', $this->route('result')) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [];
    }
}
