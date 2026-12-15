<?php

namespace App\Http\Requests\Patients;

use App\Services\Patients\DuplicateDecision;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * Accepts both the canonical field names (name, gender, age_years_approx,
 * abha_id) and the reception page's names (full_name, sex, approx_age_years,
 * id_type + id_number), and reports errors under the names the client sent.
 */
abstract class PatientDataRequest extends FormRequest
{
    /** canonical => reception page alias */
    public const ALIASES = [
        'name' => 'full_name',
        'gender' => 'sex',
        'age_years_approx' => 'approx_age_years',
        'abha_id' => 'id_number',
    ];

    /** @var list<string> keys the client actually sent */
    private array $sentKeys = [];

    protected function prepareForValidation(): void
    {
        $this->sentKeys = array_map('strval', array_keys($this->all()));

        $merge = [];
        foreach (self::ALIASES as $canonical => $alias) {
            if (! $this->exists($canonical) && $this->exists($alias)) {
                $merge[$canonical] = $this->input($alias);
            }
        }
        // Only an ABHA number has a column; other ID types are not stored yet.
        if ($this->exists('id_type') && ! $this->exists('abha_id')) {
            $merge['abha_id'] = $this->input('id_type') === 'abha' ? $this->input('id_number') : null;
        }
        foreach (['dob', 'age_years_approx', 'guardian_name', 'guardian_relation', 'abha_id'] as $key) {
            if (($merge[$key] ?? $this->input($key)) === '') {
                $merge[$key] = null;
            }
        }

        $this->merge($merge);
    }

    /**
     * The canonical patient fields, only those present in the request.
     *
     * @return array<string, mixed>
     */
    public function patientData(): array
    {
        $keys = ['name', 'gender', 'dob', 'age_years_approx', 'mobile', 'guardian_name', 'guardian_relation', 'abha_id'];

        return array_intersect_key($this->all(), array_flip($keys));
    }

    public function decision(): ?DuplicateDecision
    {
        return DuplicateDecision::fromInput(
            $this->input('duplicate_decision'),
            $this->input('duplicate_of_patient_id'),
            $this->input('duplicate_override_reason'),
        );
    }

    /** Re-key a validation failure to the field names this client used. */
    public function remap(ValidationException $e): ValidationException
    {
        $errors = [];
        foreach ($e->errors() as $key => $messages) {
            $alias = self::ALIASES[$key] ?? null;
            $useAlias = $alias !== null && in_array($alias, $this->sentKeys, true) && ! $this->hasCanonicalInRaw($key);
            $errors[$useAlias ? $alias : $key] = $messages;
        }

        return ValidationException::withMessages($errors);
    }

    protected function failedValidation(Validator $validator): void
    {
        throw $this->remap(new ValidationException($validator));
    }

    /** @return array<string, mixed> */
    protected function decisionRules(): array
    {
        return [
            'duplicate_decision' => ['nullable', 'string', 'in:'.DuplicateDecision::USE_EXISTING.','.DuplicateDecision::OVERRIDE],
            'duplicate_of_patient_id' => ['nullable', 'integer'],
            'duplicate_override_reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function hasCanonicalInRaw(string $key): bool
    {
        return in_array($key, $this->sentKeys, true);
    }
}
