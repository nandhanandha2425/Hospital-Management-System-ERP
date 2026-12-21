<?php

namespace App\Http\Requests\Lab;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Release an approved result to the patient portal. Takes NO input: the
 * releaser is the signed-in user, and anything in the body (for example
 * `released_by`) is ignored. The policy pre-checks the treating or covering doctor;
 * ResultService re-checks everything on the locked rows.
 */
class ResultReleaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('release', $this->route('result')) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [];
    }
}
