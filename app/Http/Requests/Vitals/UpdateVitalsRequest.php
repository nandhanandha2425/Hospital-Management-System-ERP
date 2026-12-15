<?php

namespace App\Http\Requests\Vitals;

use App\Services\Vitals\VitalsValidator;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateVitalsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('vital')) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return VitalsValidator::rules();
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [fn (Validator $validator) => VitalsValidator::crossChecks($validator)];
    }
}
