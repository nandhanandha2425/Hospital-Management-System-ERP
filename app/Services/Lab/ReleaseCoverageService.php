<?php

namespace App\Services\Lab;

use App\Models\LabOrder;
use App\Models\User;
use App\Services\Scheduling\DoctorDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ReleaseCoverageService
{
    public const MANAGE = 'lab.results.coverage.manage';

    public function __construct(private readonly DoctorDirectory $doctors) {}

    /** Assign a doctor for the next 24 hours, or revoke coverage when the doctor ID is null. */
    public function change(LabOrder $order, User $actor, ?int $doctorId): void
    {
        Gate::forUser($actor)->authorize('manageReleaseCoverage', $order);

        DB::transaction(function () use ($order, $actor, $doctorId) {
            $locked = LabOrder::query()->lockForUpdate()->findOrFail($order->id);
            Gate::forUser($actor)->authorize('manageReleaseCoverage', $locked);

            if ($doctorId !== null) {
                $doctor = $this->doctors->find([(int) $locked->branch_id], $doctorId);
                if (! $doctor?->hasPermission('lab.results.release') || $doctorId === (int) $actor->id || ResultService::isTreatingDoctor($doctor, $locked)) {
                    throw ValidationException::withMessages(['doctor_id' => 'Choose a different active doctor in this branch who can release lab results.']);
                }
            } elseif ($locked->release_covering_doctor_id === null) {
                return;
            }

            $previousDoctorId = $locked->release_covering_doctor_id;
            $until = $doctorId !== null ? now()->addHours(24) : null;
            $locked->forceFill([
                'release_covering_doctor_id' => $doctorId,
                'release_coverage_until' => $until,
            ])->save();

            audit($doctorId !== null ? 'lab.release_coverage.assigned' : 'lab.release_coverage.revoked', $locked, null, [
                'order_branch_id' => $locked->branch_id,
                'previous_doctor_id' => $previousDoctorId,
                'covering_doctor_id' => $doctorId,
                'coverage_until' => $until?->getTimestamp(),
            ]);
        });
    }
}
