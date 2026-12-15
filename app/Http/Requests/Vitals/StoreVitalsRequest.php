<?php

namespace App\Http\Requests\Vitals;

use App\Models\Vital;
use App\Services\Vitals\VitalsValidator;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StoreVitalsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', [Vital::class, $this->route('encounter')]) ?? false;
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
