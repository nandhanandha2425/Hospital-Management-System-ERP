<?php

namespace App\Http\Controllers\Opd;

use App\Http\Requests\Opd\WalkInRequest;
use App\Models\Appointment;
use App\Models\Encounter;
use App\Models\Patient;
use App\Services\Opd\CheckInService;
use App\Services\Opd\DoctorDirectory;
use App\Services\Opd\OpdActionRejected;
use App\Services\Opd\TokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * POST /appointments/{appointment}/check-in  (appointments.checkin)
 * POST /opd/walk-ins                          (appointments.checkin)
 *
 * Route-model binding is branch-scoped, so another branch's appointment or
 * patient is a 404. Audited by the service (opd.checked_in).
 */
class CheckInController extends OpdController
{
    public function __construct(private readonly CheckInService $checkIn) {}

    public function store(Request $request, Appointment $appointment): JsonResponse|RedirectResponse
    {
        Gate::authorize('appointments.checkin', $appointment);

        try {
            $encounter = $this->checkIn->checkInAppointment($appointment, $this->user($request));
        } catch (OpdActionRejected $e) {
            throw $this->rejected($e);
        }

        return $this->respond($request, $encounter);
    }

    public function walkIn(WalkInRequest $request, DoctorDirectory $doctors): JsonResponse|RedirectResponse
    {
        $patient = Patient::query()->find($request->integer('patient_id'));
        if ($patient === null) {
            throw ValidationException::withMessages(['patient_id' => 'Select a patient registered at your branch.']);
        }
        Gate::authorize('appointments.checkin', $patient);

        $doctor = $doctors->find($request->integer('doctor_id'), [(int) $patient->branch_id]);
        if ($doctor === null) {
            throw ValidationException::withMessages(['doctor_id' => 'Select a doctor working at this branch.']);
        }

        try {
            $encounter = $this->checkIn->registerWalkIn($patient, $doctor, $this->user($request));
        } catch (OpdActionRejected $e) {
            throw $this->rejected($e);
        }

        return $this->respond($request, $encounter, 201);
    }

    private function respond(Request $request, Encounter $encounter, int $status = 200): JsonResponse|RedirectResponse
    {
        $token = TokenService::label($encounter->token_no);

        return $this->done($request, "Checked in. Token {$token}.", [
            'encounter_id' => (string) $encounter->getKey(),
            'token' => $token,
            'status' => $encounter->status->value,
        ], $status);
    }
}
