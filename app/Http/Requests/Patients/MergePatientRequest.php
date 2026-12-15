<?php

namespace App\Http\Requests\Patients;

use App\Models\Patient;
use App\Services\Patients\PatientMergeService;
use Illuminate\Foundation\Http\FormRequest;

/** POST /patients/{patient}/merge: {patient} is merged INTO survivor_id. */
class MergePatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        $patient = $this->route('patient');

        return $patient instanceof Patient && ($this->user()?->can('merge', $patient) ?? false);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'survivor_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:'.PatientMergeService::MIN_REASON_LENGTH, 'max:500'],
        ];
    }
}
