<?php

namespace App\Services\PatientPortal;

use App\Enums\Gender;
use App\Enums\PatientLinkStatus;
use App\Models\Branch;
use App\Models\PatientAccount;
use App\Models\PatientAccountLink;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\DuplicateMatch;
use App\Services\Patients\DuplicatePatientException;
use App\Services\Patients\PatientAge;
use App\Services\Patients\PatientNameNormalizer;
use App\Services\Patients\PatientRegistrationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creates patient portal accounts and connects them to patient records.
 *
 * Enrolment in a branch either:
 * - creates a new patient record and UHID (nothing resembles the patient), or
 * - parks the sign-up as `pending` for Reception when anything resembles an
 *   existing record (same name, date of birth and gender; or a similar name and
 *   age; or the same name and mobile). Nothing is linked and no history is shown
 *   until Reception confirms who it is.
 * A mobile number shared with other patients never links them: the duplicate
 * check never matches on the mobile number alone.
 */
final class PortalAccountService
{
    public function __construct(
        private readonly PatientRegistrationService $registration,
        private readonly PatientNameNormalizer $normalizer,
        private readonly AuditLogger $audit,
    ) {}

    /** Branches a patient can choose, by name. @return Collection<int, Branch> */
    public function branches(): Collection
    {
        return Branch::query()->active()->orderBy('name')->get(['id', 'name', 'code']);
    }

    /**
     * Sign-up: create the account for a verified mobile and enrol it in the chosen branch.
     *
     * @param  array<string, mixed>  $input  name, dob (Y-m-d), gender, branch_id, own_details
     * @return array{0: PatientAccount, 1: PatientAccountLink}
     *
     * @throws ValidationException
     */
    public function register(string $verifiedMobile, array $input): array
    {
        $valid = $this->validateDetails($input);

        $account = DB::transaction(function () use ($verifiedMobile, $valid): PatientAccount {
            try {
                $account = PatientAccount::query()->create([
                    'mobile' => $verifiedMobile,
                    'mobile_verified_at' => now(),
                    'name' => $valid['name'],
                    'dob' => $valid['dob'],
                    'gender' => $valid['gender'],
                ]);
            } catch (UniqueConstraintViolationException) {
                // The same verified mobile finished sign-up in another tab a moment ago.
                return PatientAccount::query()->where('mobile', $verifiedMobile)->firstOrFail();
            }

            $this->audit->recordForPatient('patient_portal.account_created', $account, (int) $account->id, (int) $valid['branch_id']);

            return $account;
        });

        return [$account, $this->enroll($account, (int) $valid['branch_id'])];
    }

    /**
     * The account's link in a branch, creating it on first use (new record, or pending for Reception).
     *
     * @throws ValidationException when the branch is not open for booking
     */
    public function enroll(PatientAccount $account, int $branchId): PatientAccountLink
    {
        if (! Branch::query()->active()->whereKey($branchId)->exists()) {
            throw ValidationException::withMessages(['branch_id' => 'Choose one of our branches.']);
        }

        return DB::transaction(function () use ($account, $branchId): PatientAccountLink {
            // One enrolment at a time per account (double taps, two tabs).
            PatientAccount::query()->whereKey($account->id)->lockForUpdate()->first();

            $existing = $this->linkIn($account, $branchId);
            if ($existing !== null) {
                return $existing;
            }

            try {
                $patient = $this->registration->registerFromPortal($account, $branchId);
            } catch (DuplicatePatientException $e) {
                return $this->park($account, $branchId, $e->matches);
            }

            $link = PatientAccountLink::query()->create([
                'patient_account_id' => $account->id,
                'branch_id' => $branchId,
                'patient_id' => $patient->id,
                'status' => PatientLinkStatus::Active,
                'outcome' => PatientAccountLink::OUTCOME_CREATED_NEW,
            ]);

            $this->audit->recordForPatient('patient_portal.linked', $link, (int) $account->id, $branchId, [
                'patient_id' => (int) $patient->id,
                'outcome' => PatientAccountLink::OUTCOME_CREATED_NEW,
            ]);

            return $link;
        });
    }

    /** The account's link in a branch, whatever its status. */
    public function linkIn(PatientAccount $account, int $branchId): ?PatientAccountLink
    {
        return PatientAccountLink::acrossBranches()
            ->where('patient_account_id', $account->id)
            ->where('branch_id', $branchId)
            ->first();
    }

    /**
     * Sign-up details. Adults only: a child is registered at Reception with a guardian.
     *
     * @param  array<string, mixed>  $input
     * @return array{name: string, dob: string, gender: string, branch_id: int}
     *
     * @throws ValidationException
     */
    public function validateDetails(array $input): array
    {
        $branches = $this->branches();
        if ($branches->count() === 1 && blank($input['branch_id'] ?? null)) {
            $input['branch_id'] = $branches->first()->id;
        }

        $minAge = (int) config('hms.patient_portal.min_age_years', 18);
        $today = PatientAge::today();

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'dob' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today->format('Y-m-d'),
                'after_or_equal:'.$today->subYears(120)->format('Y-m-d')],
            'gender' => ['required', 'string', Rule::enum(Gender::class)],
            'branch_id' => ['required', 'integer', Rule::in($branches->pluck('id')->all())],
            'own_details' => ['accepted'],
        ], [
            'name.required' => 'Enter your full name.',
            'dob.required' => 'Enter your date of birth.',
            'dob.date_format' => 'Enter your date of birth.',
            'dob.before_or_equal' => 'Your date of birth cannot be in the future.',
            'dob.after_or_equal' => 'Check the year of your date of birth.',
            'gender.required' => 'Choose one.',
            'gender.enum' => 'Choose one.',
            'branch_id.required' => 'Choose the hospital branch you visit.',
            'branch_id.in' => 'Choose the hospital branch you visit.',
            'own_details.accepted' => 'Please confirm these are your own details.',
        ]);

        $validator->after(function ($v) use ($input, $minAge) {
            if (is_string($input['name'] ?? null) && $this->normalizer->normalize($input['name']) === '') {
                $v->errors()->add('name', 'Your name must contain letters.');
            }
            $dob = $v->errors()->has('dob') ? null : PatientAge::date((string) $input['dob']);
            if ($dob !== null && PatientAge::fromDob($dob) < $minAge) {
                $v->errors()->add('dob', "Online sign-up is for adults ({$minAge} or older). Please register a child at Reception.");
            }
        });

        $valid = $validator->validate();

        return [
            'name' => trim((string) preg_replace('/\s+/', ' ', (string) $valid['name'])),
            'dob' => (string) $valid['dob'],
            'gender' => (string) $valid['gender'],
            'branch_id' => (int) $valid['branch_id'],
        ];
    }

    /** @param list<DuplicateMatch> $matches */
    private function park(PatientAccount $account, int $branchId, array $matches): PatientAccountLink
    {
        $ids = array_values(array_unique(array_map(fn (DuplicateMatch $m) => (int) $m->patient->id, $matches)));

        $link = PatientAccountLink::query()->create([
            'patient_account_id' => $account->id,
            'branch_id' => $branchId,
            'patient_id' => null,
            'status' => PatientLinkStatus::Pending,
            'candidate_patient_ids' => $ids,
        ]);

        $this->audit->recordForPatient('patient_portal.sent_to_reception', $link, (int) $account->id, $branchId, [
            'match_count' => count($ids),
            'tiers' => array_values(array_unique(array_map(fn (DuplicateMatch $m) => $m->tier, $matches))),
        ]);

        return $link;
    }
}
