<?php

namespace App\Services\Inpatient;

use App\Enums\AdmissionEventType;
use App\Enums\AdmissionStatus;
use App\Models\Admission;
use App\Models\AdmissionEvent;
use App\Models\Bed;
use App\Models\Patient;
use App\Models\User;
use App\Services\Rbac\BranchScopeViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Admit, transfer and discharge (docs/inpatient.md). Every action is ONE
 * transaction that locks the rows it changes, in a fixed order, and re-reads
 * their state after locking, so two staff members acting at the same moment
 * can never put two patients in one bed:
 *
 *  - admit:     lock patient, lock bed, check free, create admission, occupy bed;
 *  - transfer:  lock admission, lock current + target bed (lowest id first),
 *               check target free, free the old bed and occupy the new one;
 *  - discharge: lock admission, lock its bed, free the bed, close the admission.
 *
 * The old bed is therefore released only if the whole transfer commits: any
 * failure rolls everything back and the patient stays where they were.
 * Backstops, should a bug ever skip the locks: beds.occupied_by_admission_id and
 * admissions.active_patient_id are UNIQUE, so the database refuses double booking.
 */
class AdmissionService
{
    private const ATTEMPTS = 3; // a deadlock (two staff, same beds) is retried, never surfaced

    public function admit(Patient $patient, int $bedId, User $by, ?int $attendingDoctorId, string $reason): Admission
    {
        $branchId = (int) $patient->branch_id;
        $this->assertMay($by, 'ipd.admit', $branchId);

        return DB::transaction(function () use ($patient, $bedId, $by, $attendingDoctorId, $reason, $branchId) {
            $fresh = Patient::acrossBranches()->whereKey($patient->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->merged_into_id !== null) {
                throw InpatientActionRejected::mergedPatient((int) $fresh->merged_into_id);
            }
            if ((int) $fresh->branch_id !== $branchId) {
                throw InpatientActionRejected::patientOtherBranch();
            }

            $open = Admission::acrossBranches()->where('active_patient_id', $fresh->getKey())->value('id');
            if ($open !== null) {
                throw InpatientActionRejected::alreadyAdmitted((int) $open);
            }

            if ($attendingDoctorId !== null) {
                $doctor = User::query()->find($attendingDoctorId);
                if ($doctor === null || ! $doctor->isActive() || ! $doctor->hasRole('doctor') || ! $doctor->belongsToBranch($branchId)) {
                    throw InpatientActionRejected::notADoctor();
                }
            }

            $bed = $this->lockedBed($bedId);
            $this->assertBedUsable($bed, $branchId);

            try {
                $admission = Admission::query()->create([
                    'branch_id' => $branchId,
                    'patient_id' => $fresh->getKey(),
                    'attending_doctor_id' => $attendingDoctorId,
                    'status' => AdmissionStatus::Admitted,
                    'active_patient_id' => $fresh->getKey(),
                    'reason' => $reason,
                    'admitted_at' => now(),
                    'admitted_by' => $by->getKey(),
                ]);
            } catch (UniqueConstraintViolationException) {
                // A racing request admitted the same patient first (the UNIQUE index is the backstop).
                $open = Admission::acrossBranches()->where('active_patient_id', $fresh->getKey())->value('id');
                throw InpatientActionRejected::alreadyAdmitted((int) $open);
            }

            $bed->occupied_by_admission_id = $admission->getKey();
            $bed->save();

            $this->record($admission, AdmissionEventType::Admitted, null, $bed, null, $by);

            audit('inpatient.admitted', $admission, null, [
                'patient_id' => (int) $fresh->getKey(),
                'bed_id' => (int) $bed->getKey(),
                'ward_id' => (int) $bed->ward_id,
                'attending_doctor_id' => $attendingDoctorId,
            ]);

            return $admission;
        }, self::ATTEMPTS);
    }

    public function transfer(Admission $admission, int $toBedId, User $by, string $reason): Admission
    {
        $this->assertMay($by, 'ipd.transfer', (int) $admission->branch_id);

        return DB::transaction(function () use ($admission, $toBedId, $by, $reason) {
            $locked = $this->lockedAdmission($admission);
            $branchId = (int) $locked->branch_id;

            $current = Bed::acrossBranches()->where('occupied_by_admission_id', $locked->getKey())->first();
            if ($current === null) {
                throw InpatientActionRejected::noCurrentBed((int) $locked->getKey());
            }
            if ($toBedId === (int) $current->getKey()) {
                throw InpatientActionRejected::sameBed();
            }

            // Lock both beds, lowest id first, so two transfers touching the same beds cannot deadlock each other.
            $beds = Bed::acrossBranches()->whereIn('id', [(int) $current->getKey(), $toBedId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $beds->get((int) $current->getKey());
            $to = $beds->get($toBedId);
            if ($from === null || (int) $from->occupied_by_admission_id !== (int) $locked->getKey()) {
                throw InpatientActionRejected::noCurrentBed((int) $locked->getKey());
            }
            if ($to === null) {
                throw InpatientActionRejected::bedNotFound();
            }

            // Every check happens BEFORE the first write, so a refusal leaves both beds untouched.
            $this->assertBedUsable($to, $branchId);

            // The UNIQUE index forbids one admission in two beds even for an instant, so free the old bed first.
            // It stays released only if the transaction commits.
            $from->occupied_by_admission_id = null;
            $from->save();
            $to->occupied_by_admission_id = $locked->getKey();
            $to->save();

            $this->record($locked, AdmissionEventType::Transferred, $from, $to, $reason, $by);

            audit('inpatient.transferred', $locked, $reason, [
                'patient_id' => (int) $locked->patient_id,
                'from_bed_id' => (int) $from->getKey(),
                'to_bed_id' => (int) $to->getKey(),
            ]);

            return $locked;
        }, self::ATTEMPTS);
    }

    public function discharge(Admission $admission, User $by, string $note): Admission
    {
        $this->assertMay($by, 'ipd.discharge', (int) $admission->branch_id);

        return DB::transaction(function () use ($admission, $by, $note) {
            $locked = $this->lockedAdmission($admission);

            $bed = Bed::acrossBranches()->where('occupied_by_admission_id', $locked->getKey())->lockForUpdate()->first();
            if ($bed === null) {
                throw InpatientActionRejected::noCurrentBed((int) $locked->getKey());
            }

            $bed->occupied_by_admission_id = null;
            $bed->save();

            $locked->status = AdmissionStatus::Discharged;
            $locked->active_patient_id = null;
            $locked->discharged_at = now();
            $locked->discharged_by = $by->getKey();
            $locked->discharge_note = $note;
            $locked->save();

            $this->record($locked, AdmissionEventType::Discharged, $bed, null, $note, $by);

            audit('inpatient.discharged', $locked, null, [
                'patient_id' => (int) $locked->patient_id,
                'bed_id' => (int) $bed->getKey(),
            ]);

            return $locked;
        }, self::ATTEMPTS);
    }

    /** Lock the admission row and make sure it is still open. */
    private function lockedAdmission(Admission $admission): Admission
    {
        $locked = Admission::acrossBranches()->whereKey($admission->getKey())->lockForUpdate()->firstOrFail();
        if ($locked->status !== AdmissionStatus::Admitted) {
            throw InpatientActionRejected::notAdmitted();
        }

        return $locked;
    }

    private function lockedBed(int $bedId): Bed
    {
        return Bed::acrossBranches()->whereKey($bedId)->lockForUpdate()->first() ?? throw InpatientActionRejected::bedNotFound();
    }

    private function assertBedUsable(Bed $bed, int $branchId): void
    {
        if ((int) $bed->branch_id !== $branchId) {
            throw InpatientActionRejected::bedOtherBranch();
        }
        if (! $bed->is_active) {
            throw InpatientActionRejected::bedOutOfService();
        }
        if ($bed->occupied_by_admission_id !== null) {
            throw InpatientActionRejected::bedTaken();
        }
    }

    protected function record(Admission $admission, AdmissionEventType $type, ?Bed $from, ?Bed $to, ?string $reason, User $by): void
    {
        AdmissionEvent::query()->create([
            'branch_id' => $admission->branch_id,
            'admission_id' => $admission->getKey(),
            'type' => $type,
            'from_bed_id' => $from?->getKey(),
            'to_bed_id' => $to?->getKey(),
            'reason' => $reason,
            'performed_by' => $by->getKey(),
            'occurred_at' => now(),
        ]);
    }

    private function assertMay(User $by, string $permission, int $branchId): void
    {
        if (! $by->hasPermission($permission)) {
            throw new AuthorizationException('You may not do this.');
        }
        if (! $by->belongsToBranch($branchId)) {
            throw new BranchScopeViolation('You cannot act on another branch.');
        }
    }
}
