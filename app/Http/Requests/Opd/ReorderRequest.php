<?php

namespace App\Http\Requests\Opd;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Exactly one of direction (up|down, one step among waiting patients),
 * position (1-based among waiting) or priority (explicit queue_priority),
 * plus a reason of at least 5 characters (stored and audited).
 */
class ReorderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'direction' => ['nullable', 'required_without_all:position,priority', 'prohibits:position,priority', 'in:up,down'],
            'position' => ['nullable', 'required_without_all:direction,priority', 'prohibits:priority', 'integer', 'min:1', 'max:1000'],
            'priority' => ['nullable', 'required_without_all:direction,position', 'integer', 'min:-1000', 'max:1000'],
        ];
    }
}
