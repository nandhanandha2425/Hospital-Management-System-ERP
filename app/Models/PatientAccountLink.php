<?php

namespace App\Models;

use App\Enums\PatientLinkStatus;
use App\Models\Concerns\BelongsToBranch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Connects a patient portal account to one patient record in one branch.
 *
 * - `active`: the account may see that patient's released records and book for them.
 * - `pending`: the sign-up resembled an existing record (same name and date of
 *   birth, or similar name and age): Reception confirms who it is first.
 * - `rejected`: Reception could not confirm the identity.
 *
 * Branch-scoped for staff (Reception sees its own branches' sign-ups). Portal
 * code reads it with acrossBranches() filtered by the signed-in account.
 *
 * @property int $id
 * @property int $patient_account_id
 * @property int $branch_id
 * @property int|null $patient_id
 * @property PatientLinkStatus $status
 * @property list<int>|null $candidate_patient_ids
 * @property string|null $outcome
 * @property int|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable $created_at
 */
class PatientAccountLink extends Model
{
    use BelongsToBranch;

    public const OUTCOME_CREATED_NEW = 'created_new';

    public const OUTCOME_LINKED_EXISTING = 'linked_existing';

    public const OUTCOME_NEW_RECORD_BY_RECEPTION = 'new_record_by_reception';

    public const OUTCOME_REJECTED = 'rejected';

    protected $fillable = [
        'patient_account_id', 'branch_id', 'patient_id', 'status', 'candidate_patient_ids',
        'outcome', 'reviewed_by', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => PatientLinkStatus::class,
            'candidate_patient_ids' => 'array',
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PatientAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(PatientAccount::class, 'patient_account_id');
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isActive(): bool
    {
        return $this->status === PatientLinkStatus::Active;
    }

    public function isPending(): bool
    {
        return $this->status === PatientLinkStatus::Pending;
    }
}
