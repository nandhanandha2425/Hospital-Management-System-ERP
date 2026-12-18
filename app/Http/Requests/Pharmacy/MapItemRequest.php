<?php

namespace App\Http\Requests\Pharmacy;

use Illuminate\Foundation\Http\FormRequest;

class MapItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:prescriptions.dispense` route middleware + DispensingPolicy in the service
    }

    public function rules(): array
    {
        return ['medicine_id' => ['required', 'integer']];
    }
}
