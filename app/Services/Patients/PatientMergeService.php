<?php

namespace App\Services\Patients;

use App\Models\Appointment;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\User;
use App\Models\Vital;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Merges a duplicate record (the "loser") into the record that survives.
 *
 * In one transaction: appointments, encounters and vitals move to the
 * survivor; records already merged into, or linked as duplicates of, the
 * loser are re-pointed at the survivor; the loser gets `merged_into_id` and
 * loses its `dedup_key`. Nothing is deleted. Audited `patient.merged` with the
 * reason and the moved-row counts. Admin only (`patients.merge`).
 */
class PatientMergeService
{
    public const MIN_REASON_LENGTH = 10;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return Patient the survivor
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function merge(Patient $loser, Patient $survivor, string $reason, User $by): Patient
    {
        $reason = trim($reason);

        if (! $by->hasPermission('patients.merge')
            || ! $by->belongsToBranch((int) $loser->branch_id)
            || ! $by->belongsToBranch((int) $survivor->branch_id)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
        if (mb_strlen($reason) < self::MIN_REASON_LENGTH) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of at least '.self::MIN_REASON_LENGTH.' characters.']);
        }
        if ((int) $loser->id === (int) $survivor->id) {
            throw ValidationException::withMessages(['survivor_id' => 'A record cannot be merged into itself.']);
        }
        if ((int) $loser->branch_id !== (int) $survivor->branch_id) {
            throw ValidationException::withMessages(['survivor_id' => 'Both records must belong to the same branch.']);
        }

        return DB::transaction(function () use ($loser, $survivor, $reason, $by): Patient {
            // Re-read both rows under lock so a concurrent merge cannot interleave.
            $locked = Patient::acrossBranches()->whereKey([$loser->id, $survivor->id])->lockForUpdate()->get()->keyBy('id');
            $loser = $locked[$loser->id];
            $survivor = $locked[$survivor->id];

            if ($loser->merged_into_id !== null || $survivor->merged_into_id !== null) {
                throw ValidationException::withMessages(['survivor_id' => 'One of the records has already been merged.']);
            }

            $moved = [];
            foreach (['appointments' => Appointment::class, 'encounters' => Encounter::class, 'vitals' => Vital::class] as $key => $model) {
                $moved[$key.'_moved'] = $model::acrossBranches()
                    ->where('patient_id', $loser->id)
                    ->update(['patient_id' => $survivor->id, 'updated_at' => now()]);
            }

            Patient::acrossBranches()->where('merged_into_id', $loser->id)->update(['merged_into_id' => $survivor->id]);
            Patient::acrossBranches()->where('duplicate_of_patient_id', $loser->id)->whereKeyNot($survivor->id)
                ->update(['duplicate_of_patient_id' => $survivor->id]);

            $loser->merged_into_id = $survivor->id;
            $loser->dedup_key = null;
            $loser->save();

            $this->audit->record('patient.merged', $loser, $reason, [
                'survivor_id' => (int) $survivor->id,
                ...$moved,
            ], $by->id);

            return $survivor->refresh();
        });
    }
}
