<?php

namespace App\Services\Patients;

use App\Enums\Gender;
use App\Models\Patient;
use App\Models\PatientAccount;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Rbac\BranchContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Registers and edits patients. The server is the authority on duplicates:
 * the detector runs inside the saving transaction, right before the insert,
 * whatever the form showed earlier, and the unique `dedup_key` catches a
 * duplicate inserted by a concurrent request between that check and the save.
 *
 * Input keys (canonical): name, gender (male|female|other), dob (Y-m-d) OR
 * age_years_approx, mobile (Indian 10-digit, optional +91/0), guardian_name +
 * guardian_relation (required under 18), abha_id (optional), branch_id
 * (optional, defaults to the user's acting branch).
 *
 * Never logs or audits names, mobiles or dates of birth: audit rows carry IDs.
 */
class PatientRegistrationService
{
    public const MINOR_AGE = 18;

    /** Fields a user edits; their NAMES (never values) are audited on update. */
    public const EDITABLE = ['name', 'gender', 'dob', 'age_years_approx', 'mobile', 'guardian_name', 'guardian_relation', 'abha_id'];

    /** Changing any of these re-runs the duplicate check. */
    public const IDENTITY_FIELDS = ['name', 'gender', 'dob', 'age_years_approx', 'mobile'];

    public function __construct(
        private readonly PatientNameNormalizer $normalizer,
        private readonly DuplicateDetector $detector,
        private readonly UhidGenerator $uhids,
        private readonly AuditLogger $audit,
        private readonly BranchContext $branches,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return Patient the new patient, or the existing one for a `use_existing`
     *                 decision (check `$patient->wasRecentlyCreated`)
     *
     * @throws ValidationException
     * @throws DuplicatePatientException when matches exist and no decision was given
     * @throws AuthorizationException
     */
    public function register(array $data, User $by, ?DuplicateDecision $decision = null): Patient
    {
        if (! $by->hasPermission('patients.create')) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $clean = $this->validate($data, $by);
        $this->assertDecisionValid($decision);
        $identity = $this->identity($clean);

        try {
            return DB::transaction(function () use ($clean, $identity, $by, $decision): Patient {
                $matches = $this->detector->find($identity);

                if ($decision?->type === DuplicateDecision::USE_EXISTING) {
                    return $this->reuse($matches, $decision, $by);
                }

                if ($matches !== [] && $decision === null) {
                    throw new DuplicatePatientException($matches);
                }

                $override = $matches !== [] ? $this->chosenMatch($matches, $decision?->patientId) : null;

                $patient = new Patient([
                    'branch_id' => $identity->branchId,
                    'uhid' => $this->uhids->next($identity->branchId),
                    ...$clean['attributes'],
                    'name_normalized' => $identity->nameNormalized,
                    'name_phonetic' => $identity->namePhonetic,
                    'dedup_key' => $override === null ? $identity->dedupKey() : null,
                    'duplicate_of_patient_id' => $override?->patient->id,
                    'duplicate_override_reason' => $override !== null ? $decision?->reason : null,
                    'created_by' => $by->id,
                ]);
                $patient->save();

                $this->audit->record('patient.created', $patient, metadata: [
                    'duplicate_override' => $override !== null,
                ], userId: $by->id);

                if ($override !== null) {
                    $this->audit->record('patient.duplicate_override', $patient, $decision?->reason, [
                        'matched_patient_id' => (int) $override->patient->id,
                        'tier' => $override->tier,
                        'reasons' => $override->reasons,
                        'match_count' => count($matches),
                    ], $by->id);
                }

                return $patient;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw $this->raceToDuplicate($e, $identity);
        }
    }

    /**
     * Register the adult who signed up on the patient portal, in the branch they
     * chose, from their verified mobile and the details they typed. There is no
     * staff author (`created_by` is NULL, `registered_via` is patient_portal).
     *
     * Never links or reuses a record: when the duplicate check (re-run here,
     * inside the transaction) finds anything, it throws and the caller sends the
     * sign-up to Reception. A shared mobile number alone never matches.
     *
     * @throws DuplicatePatientException
     * @throws ValidationException
     */
    public function registerFromPortal(PatientAccount $account, int $branchId): Patient
    {
        $clean = [
            'branch_id' => $branchId,
            'attributes' => $this->validateAttributes([
                'name' => $account->name,
                'gender' => $account->gender->value,
                'dob' => $account->dob->format('Y-m-d'),
                'mobile' => $account->mobile,
            ]),
        ];
        $identity = $this->identity($clean);

        try {
            return DB::transaction(function () use ($clean, $identity, $account): Patient {
                $matches = $this->detector->find($identity);
                if ($matches !== []) {
                    throw new DuplicatePatientException($matches, 'Online sign-up resembles an existing record');
                }

                $patient = new Patient([
                    'branch_id' => $identity->branchId,
                    'uhid' => $this->uhids->next($identity->branchId),
                    ...$clean['attributes'],
                    'name_normalized' => $identity->nameNormalized,
                    'name_phonetic' => $identity->namePhonetic,
                    'dedup_key' => $identity->dedupKey(),
                    'created_by' => null,
                    'registered_via' => 'patient_portal',
                ]);
                $patient->save();

                $this->audit->recordForPatient('patient.created', $patient, (int) $account->id, $identity->branchId, [
                    'duplicate_override' => false,
                    'registered_via' => 'patient_portal',
                ]);

                return $patient;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw $this->raceToDuplicate($e, $identity);
        }
    }

    /**
     * Edit demographics. Changing name, DOB, age, gender or mobile re-runs the
     * duplicate check (the patient itself and records merged into it excluded).
     *
     * @param  array<string, mixed>  $data  partial: only the keys to change
     *
     * @throws ValidationException
     * @throws DuplicatePatientException
     */
    public function update(Patient $patient, array $data, User $by, ?DuplicateDecision $decision = null): Patient
    {
        if (! $by->hasPermission('patients.edit') || ! $by->belongsToBranch((int) $patient->branch_id)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['patient' => 'This record was merged into another patient and cannot be edited.']);
        }
        if ($decision?->type === DuplicateDecision::USE_EXISTING) {
            throw ValidationException::withMessages(['duplicate_decision' => 'Use the merge action to combine two existing records.']);
        }

        $current = [
            'name' => $patient->name,
            'gender' => $patient->gender->value,
            'dob' => $patient->dob?->format('Y-m-d'),
            'age_years_approx' => $patient->age_years_approx,
            'mobile' => $patient->mobile,
            'guardian_name' => $patient->guardian_name,
            'guardian_relation' => $patient->guardian_relation,
            'abha_id' => $patient->abha_id,
        ];
        $incoming = array_intersect_key($data, array_flip(self::EDITABLE));
        // A new DOB replaces an approximate age and vice versa.
        if (array_key_exists('dob', $incoming) && filled($incoming['dob'])) {
            $incoming['age_years_approx'] = null;
        } elseif (array_key_exists('age_years_approx', $incoming) && filled($incoming['age_years_approx'])) {
            $incoming['dob'] = null;
        }

        $clean = $this->validate([...$current, ...$incoming, 'branch_id' => $patient->branch_id], $by);
        $this->assertDecisionValid($decision);
        $identity = $this->identity($clean);

        $patient->fill($clean['attributes']);
        $changed = array_values(array_filter(self::EDITABLE, fn (string $f) => $patient->isDirty($f)));
        if ($changed === []) {
            return $patient;
        }

        $identityChanged = array_intersect($changed, self::IDENTITY_FIELDS) !== [];
        $patient->name_normalized = $identity->nameNormalized;
        $patient->name_phonetic = $identity->namePhonetic;

        try {
            return DB::transaction(function () use ($patient, $identity, $identityChanged, $changed, $decision, $by): Patient {
                $override = null;
                if ($identityChanged) {
                    $self = [(int) $patient->id, ...Patient::acrossBranches()->where('merged_into_id', $patient->id)->pluck('id')->map(fn ($id) => (int) $id)->all()];
                    $matches = $this->detector->find($identity, $self);

                    if ($matches !== [] && $decision === null) {
                        throw new DuplicatePatientException($matches, 'Possible duplicate after edit of patient '.$patient->id);
                    }
                    $override = $matches !== [] ? $this->chosenMatch($matches, $decision?->patientId) : null;
                }

                if ($override !== null) {
                    $patient->dedup_key = null;
                    $patient->duplicate_of_patient_id = $override->patient->id;
                    $patient->duplicate_override_reason = $decision?->reason;
                } elseif ($identityChanged) {
                    // A record saved over a duplicate warning keeps a null key so it cannot collide with its twin.
                    $patient->dedup_key = $patient->duplicate_of_patient_id === null ? $identity->dedupKey() : null;
                }

                $patient->save();

                $this->audit->record('patient.updated', $patient, metadata: ['fields' => $changed], userId: $by->id);

                if ($override !== null) {
                    $this->audit->record('patient.duplicate_override', $patient, $decision?->reason, [
                        'matched_patient_id' => (int) $override->patient->id,
                        'tier' => $override->tier,
                        'reasons' => $override->reasons,
                        'on_update' => true,
                    ], $by->id);
                }

                return $patient;
            });
        } catch (UniqueConstraintViolationException $e) {
            $patient->refresh();
            throw $this->raceToDuplicate($e, $identity, (int) $patient->id);
        }
    }

    /**
     * Run the duplicate check without saving (the reception page's live check).
     *
     * @param  array<string, mixed>  $data  name, gender, dob / age_years_approx, optional mobile
     * @return list<DuplicateMatch>
     */
    public function check(array $data, User $by): array
    {
        $branchId = $this->branchId($data, $by);
        $dob = PatientAge::date(is_string($data['dob'] ?? null) ? $data['dob'] : null);
        $name = is_string($data['name'] ?? null) ? $data['name'] : '';
        $approx = is_numeric($data['age_years_approx'] ?? null) ? (int) $data['age_years_approx'] : null;

        return $this->detector->find(new PatientIdentity(
            $branchId,
            $this->normalizer->normalize($name),
            $this->normalizer->phonetic($name),
            $dob,
            $dob !== null ? PatientAge::fromDob($dob) : $approx,
            is_string($data['gender'] ?? null) ? $data['gender'] : '',
            MobileNumber::normalize($data['mobile'] ?? null),
        ));
    }

    /**
     * Validation rules for the canonical keys (shared with the form requests).
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $today = PatientAge::today()->format('Y-m-d');

        return [
            'name' => ['required', 'string', 'max:150'],
            'gender' => ['required', 'string', Rule::enum(Gender::class)],
            'dob' => ['nullable', 'required_without:age_years_approx', 'date_format:Y-m-d', 'before_or_equal:'.$today,
                'after_or_equal:'.PatientAge::today()->subYears(130)->format('Y-m-d')],
            'age_years_approx' => ['nullable', 'required_without:dob', 'integer', 'min:0', 'max:120'],
            'mobile' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail) {
                if (MobileNumber::normalize($value) === null) {
                    $fail('Enter a 10 digit Indian mobile number starting with 6 to 9.');
                }
            }],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'guardian_relation' => ['nullable', 'string', 'max:50'],
            'abha_id' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{attributes: array<string, mixed>, branch_id: int}
     *
     * @throws ValidationException
     */
    private function validate(array $data, User $by): array
    {
        $attributes = $this->validateAttributes($data);

        return ['branch_id' => $this->branchId($data, $by), 'attributes' => $attributes];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validateAttributes(array $data): array
    {
        $validator = Validator::make($data, self::rules(), [
            'dob.required_without' => 'Enter the date of birth or an approximate age.',
            'age_years_approx.required_without' => 'Enter the date of birth or an approximate age.',
        ]);

        $validator->after(function ($v) use ($data) {
            if (is_string($data['name'] ?? null) && $this->normalizer->normalize($data['name']) === '') {
                $v->errors()->add('name', 'The name must contain letters.');
            }
            $age = $this->ageOf($data);
            if ($age !== null && $age < self::MINOR_AGE) {
                foreach (['guardian_name' => 'Guardian name', 'guardian_relation' => 'Guardian relation'] as $field => $label) {
                    if (! is_string($data[$field] ?? null) || trim($data[$field]) === '') {
                        $v->errors()->add($field, $label.' is required for a patient under 18.');
                    }
                }
            }
        });

        $valid = $validator->validate();
        $dob = filled($valid['dob'] ?? null) ? (string) $valid['dob'] : null;

        return [
            'name' => trim((string) preg_replace('/\s+/', ' ', (string) $valid['name'])),
            'gender' => $valid['gender'],
            'dob' => $dob,
            'age_years_approx' => $dob === null ? (int) $valid['age_years_approx'] : null,
            'mobile' => MobileNumber::normalize($valid['mobile']),
            'guardian_name' => filled($valid['guardian_name'] ?? null) ? trim($valid['guardian_name']) : null,
            'guardian_relation' => filled($valid['guardian_relation'] ?? null) ? trim($valid['guardian_relation']) : null,
            'abha_id' => filled($valid['abha_id'] ?? null) ? trim($valid['abha_id']) : null,
        ];
    }

    /** @param array<string, mixed> $data */
    private function ageOf(array $data): ?int
    {
        $dob = is_string($data['dob'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['dob']) === 1 ? $data['dob'] : null;
        if ($dob !== null) {
            return PatientAge::fromDob($dob);
        }

        return is_numeric($data['age_years_approx'] ?? null) ? (int) $data['age_years_approx'] : null;
    }

    /** @param array<string, mixed> $data */
    private function branchId(array $data, User $by): int
    {
        $branchId = is_numeric($data['branch_id'] ?? null)
            ? (int) $data['branch_id']
            : $this->branches->currentBranchId($by);

        if ($branchId === null || ! $by->belongsToBranch($branchId)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return $branchId;
    }

    /** @param array{attributes: array<string, mixed>, branch_id: int} $clean */
    private function identity(array $clean): PatientIdentity
    {
        $a = $clean['attributes'];
        $dob = $a['dob'] !== null ? CarbonImmutable::createFromFormat('!Y-m-d', $a['dob'], PatientAge::TIMEZONE) : null;

        return new PatientIdentity(
            $clean['branch_id'],
            $this->normalizer->normalize($a['name']),
            $this->normalizer->phonetic($a['name']),
            $dob ?: null,
            $dob ? PatientAge::fromDob($dob) : $a['age_years_approx'],
            $a['gender'],
            $a['mobile'],
        );
    }

    private function assertDecisionValid(?DuplicateDecision $decision): void
    {
        if ($decision?->isOverride() && ! $decision->hasValidReason()) {
            throw ValidationException::withMessages([
                'duplicate_override_reason' => 'Give a reason of at least '.DuplicateDecision::MIN_REASON_LENGTH.' characters for saving over a duplicate warning.',
            ]);
        }
    }

    /** @param list<DuplicateMatch> $matches */
    private function reuse(array $matches, DuplicateDecision $decision, User $by): Patient
    {
        $chosen = $decision->patientId !== null ? $this->matchFor($matches, $decision->patientId) : null;

        if ($chosen === null) {
            throw ValidationException::withMessages([
                'duplicate_of_patient_id' => 'The chosen record is not one of the current matches. Search again.',
            ]);
        }

        $this->audit->record('patient.duplicate_reused', $chosen->patient, metadata: [
            'tier' => $chosen->tier,
            'reasons' => $chosen->reasons,
        ], userId: $by->id);

        return $chosen->patient;
    }

    /** @param list<DuplicateMatch> $matches */
    private function chosenMatch(array $matches, ?int $patientId): DuplicateMatch
    {
        return ($patientId !== null ? $this->matchFor($matches, $patientId) : null) ?? $matches[0];
    }

    /** The match for a patient id, following merges of the chosen id. @param list<DuplicateMatch> $matches */
    private function matchFor(array $matches, int $patientId): ?DuplicateMatch
    {
        $chosen = Patient::acrossBranches()->find($patientId);
        $survivorId = $chosen !== null ? $this->detector->survivor($chosen)?->id : null;

        foreach ($matches as $match) {
            if ((int) $match->patient->id === (int) $survivorId) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Another request saved the same identity between our check and our insert.
     * Report it as a hard duplicate; rethrow anything that is not that race.
     */
    private function raceToDuplicate(UniqueConstraintViolationException $e, PatientIdentity $identity, ?int $selfId = null): \Throwable
    {
        $key = $identity->dedupKey();
        $existing = $key === null ? null : Patient::acrossBranches()
            ->where('dedup_key', $key)
            ->when($selfId !== null, fn ($q) => $q->whereKeyNot($selfId))
            ->first();

        if ($existing === null) {
            return $e;
        }

        $survivor = $this->detector->survivor($existing) ?? $existing;

        return new DuplicatePatientException(
            [new DuplicateMatch($survivor, DuplicateMatch::TIER_HARD, [DuplicateMatch::REASON_SAME_DEDUP_KEY])],
            'Duplicate detected at save time',
        );
    }
}
