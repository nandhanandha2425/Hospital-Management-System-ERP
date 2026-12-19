<?php

namespace App\Http\Controllers\Inpatient;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inpatient\AdmitRequest;
use App\Http\Requests\Inpatient\DischargeRequest;
use App\Http\Requests\Inpatient\TransferRequest;
use App\Models\Admission;
use App\Models\Patient;
use App\Services\Inpatient\AdmissionService;
use App\Services\Inpatient\InpatientActionRejected;
use App\Services\Inpatient\WardPresenter;
use App\Services\Opd\DoctorDirectory;
use App\Services\Patients\PatientPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admit, view, transfer and discharge. Route middleware holds the permission
 * (ipd.admit / ipd.view / ipd.transfer / ipd.discharge); route-model binding is
 * branch-scoped, so another branch's admission is a 404. AdmissionService does
 * the work in one locked transaction and audits it.
 */
class AdmissionController extends Controller
{
    public function __construct(private readonly AdmissionService $admissions) {}

    public function create(Request $request, WardPresenter $presenter, DoctorDirectory $doctors, PatientPresenter $patients): Response
    {
        $id = filter_var($request->query('patient_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $patient = $id ? Patient::query()->whereNull('merged_into_id')->find($id) : null;
        $beds = $presenter->availableBeds();
        $bedId = (int) $request->query('bed_id');

        return Inertia::render('hms/inpatient/AdmitForm', [
            'patient' => $patient ? $patients->searchItem($patient) : null,
            'available_beds' => $beds,
            'selected_bed_id' => collect($beds)->contains('id', $bedId) ? $bedId : null,
            'doctors' => $doctors->atBranches($request->user()->branchIds())->map(fn ($d) => ['id' => (int) $d->getKey(), 'name' => $d->name])->values(),
            'endpoints' => [
                'patient_search' => route('patients.search', absolute: false),
                'store' => route('inpatient.admissions.store', absolute: false),
                'ward' => route('inpatient.ward', absolute: false),
            ],
        ]);
    }

    public function store(AdmitRequest $request): RedirectResponse
    {
        $patient = Patient::query()->whereNull('merged_into_id')->find($request->integer('patient_id'));
        if ($patient === null) {
            throw ValidationException::withMessages(['patient_id' => 'Select a patient registered at your branch.']);
        }
        Gate::authorize('ipd.admit', $patient);

        $admission = $this->run(fn () => $this->admissions->admit(
            $patient,
            $request->integer('bed_id'),
            $request->user(),
            $request->filled('attending_doctor_id') ? $request->integer('attending_doctor_id') : null,
            trim((string) $request->input('reason')),
        ));

        return redirect()->route('inpatient.admissions.show', $admission)->with('success', 'Patient admitted.');
    }

    public function show(Request $request, Admission $admission, WardPresenter $presenter): Response
    {
        Gate::authorize('ipd.view', $admission);
        $admission->load(['patient', 'currentBed.ward', 'attendingDoctor', 'admittedBy', 'dischargedBy', 'events.fromBed.ward', 'events.toBed.ward', 'events.performedBy']);
        $user = $request->user();

        return Inertia::render('hms/inpatient/AdmissionShow', [
            'admission' => $presenter->admissionRow($admission) + [
                'reason' => $admission->reason,
                'admitted_by' => $admission->admittedBy?->name,
                'discharged_at' => $admission->discharged_at?->toIso8601String(),
                'discharged_by' => $admission->dischargedBy?->name,
                'discharge_note' => $admission->discharge_note,
            ],
            'events' => $admission->events->map(fn ($e) => [
                'id' => (int) $e->getKey(),
                'type' => $e->type->value,
                'from_bed' => $e->fromBed ? $e->fromBed->ward?->name.' / '.$e->fromBed->code : null,
                'to_bed' => $e->toBed ? $e->toBed->ward?->name.' / '.$e->toBed->code : null,
                'reason' => $e->reason,
                'by' => $e->performedBy?->name,
                'at' => $e->occurred_at->toIso8601String(),
            ])->values(),
            'available_beds' => $admission->isAdmitted() && $user->hasPermission('ipd.transfer') ? $presenter->availableBeds() : [],
            'can' => [
                'transfer' => $admission->isAdmitted() && $user->hasPermission('ipd.transfer'),
                'discharge' => $admission->isAdmitted() && $user->hasPermission('ipd.discharge'),
            ],
            'endpoints' => [
                'ward' => route('inpatient.ward', absolute: false),
                'transfer' => route('inpatient.admissions.transfer', $admission, absolute: false),
                'discharge' => route('inpatient.admissions.discharge', $admission, absolute: false),
            ],
            'notice' => $request->session()->get('success'),
        ]);
    }

    public function transfer(TransferRequest $request, Admission $admission): RedirectResponse
    {
        Gate::authorize('ipd.transfer', $admission);

        $this->run(fn () => $this->admissions->transfer($admission, $request->integer('bed_id'), $request->user(), trim((string) $request->input('reason'))), 'bed_id');

        return back()->with('success', 'Patient moved to the new bed. The old bed is free.');
    }

    public function discharge(DischargeRequest $request, Admission $admission): RedirectResponse
    {
        Gate::authorize('ipd.discharge', $admission);

        $this->run(fn () => $this->admissions->discharge($admission, $request->user(), trim((string) $request->input('note'))), 'note');

        return back()->with('success', 'Patient discharged. The bed is free.');
    }

    /**
     * A business-rule refusal becomes a 422 on the rule's field (the page shows it next to the field).
     * Refusals about the admission as a whole have no field on the form, so they go to $formField.
     */
    private function run(callable $action, string $formField = 'patient_id'): mixed
    {
        try {
            return $action();
        } catch (InpatientActionRejected $e) {
            $field = in_array($e->field, ['admission', 'inpatient'], true) ? $formField : $e->field;

            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }
}
