<?php

namespace App\Http\Controllers\Opd;

use App\Http\Requests\Opd\WalkInRequest;
use App\Models\Appointment;
use App\Models\Encounter;
use App\Models\Patient;
use App\Services\Opd\CheckInService;
use App\Services\Opd\DoctorDirectory;
use App\Services\Opd\OpdActionRejected;
use App\Services\Opd\QueuePresenter;
use App\Services\Opd\TokenService;
use App\Services\Patients\PatientPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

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

    public function createWalkIn(Request $request, DoctorDirectory $doctors, QueuePresenter $queue, PatientPresenter $patients): Response
    {
        $id = filter_var($request->query('patient_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $patient = $id ? Patient::query()->whereNull('merged_into_id')->find($id) : null;

        return Inertia::render('hms/reception/WalkIn', [
            'patient' => $patient ? $patients->searchItem($patient) : null,
            'doctors' => $doctors->atBranches($this->user($request)->branchIds())->map($queue->doctor(...))->values(),
            'endpoints' => [
                'patient_search' => route('patients.search', absolute: false),
                'store' => route('opd.walk-ins.store', absolute: false),
                'desk' => route('opd.desk', absolute: false),
            ],
        ]);
    }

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
        $patient = Patient::query()->whereNull('merged_into_id')->find($request->integer('patient_id'));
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

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return $this->respond($request, $encounter, 201);
        }

        return redirect()->route('opd.desk')->with('success', $this->checkInMessage($encounter));
    }

    private function respond(Request $request, Encounter $encounter, int $status = 200): JsonResponse|RedirectResponse
    {
        $token = TokenService::label($encounter->token_no);

        return $this->done($request, $this->checkInMessage($encounter), [
            'encounter_id' => (string) $encounter->getKey(),
            'token' => $token,
            'status' => $encounter->status->value,
        ], $status);
    }

    private function checkInMessage(Encounter $encounter): string
    {
        return 'Checked in. Token '.TokenService::label($encounter->token_no).'.';
    }
}
