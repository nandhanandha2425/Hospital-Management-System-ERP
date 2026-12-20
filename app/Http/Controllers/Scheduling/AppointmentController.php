<?php

namespace App\Http\Controllers\Scheduling;

use App\Http\Controllers\Controller;
use App\Http\Requests\Scheduling\AppointmentIndexRequest;
use App\Http\Requests\Scheduling\CancelAppointmentRequest;
use App\Http\Requests\Scheduling\RescheduleAppointmentRequest;
use App\Http\Requests\Scheduling\SlotsRequest;
use App\Http\Requests\Scheduling\StoreAppointmentRequest;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Services\Patients\PatientPresenter;
use App\Services\Rbac\BranchContext;
use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\DoctorDirectory;
use App\Services\Scheduling\SchedulingException;
use App\Services\Scheduling\Slot;
use App\Services\Scheduling\SlotGenerator;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Appointment list, slot grid, booking, cancel, reschedule and no-show.
 * Routes carry `can:appointments.*`; each action also runs the policy, and the
 * branch scope on Appointment makes other branches' rows a 404.
 * Messages and flashes never contain patient names.
 */
class AppointmentController extends Controller
{
    use RespondsToSchedulingErrors;

    public function __construct(
        private readonly AppointmentService $appointments,
        private readonly SlotGenerator $slots,
        private readonly DoctorDirectory $doctors,
        private readonly BranchContext $branches,
    ) {}

    /** Day list (Inertia page, or JSON for `Accept: application/json`). */
    public function index(AppointmentIndexRequest $request): JsonResponse|Response
    {
        Gate::authorize('viewAny', Appointment::class);

        $user = $request->user();
        $day = SlotGenerator::localDay($request->validated('date') ?? now());
        $doctorId = AppointmentPolicy::seesOwnOnly($user) ? $user->id : $request->integer('doctor_id');

        $rows = $this->dayRows($day, $doctorId);

        if ($request->wantsJson()) {
            return response()->json(['date' => $day->format('Y-m-d'), 'data' => $rows]);
        }

        return $this->page($request, $day->format('Y-m-d'), $doctorId ? (string) $doctorId : '', $rows->all());
    }

    /** The appointments of one local day, optionally for one doctor, as list rows. */
    private function dayRows(CarbonInterface $day, ?int $doctorId): Collection
    {
        return Appointment::query()
            ->with(['patient', 'doctor:id,name'])
            ->where('slot_start', '>=', $day->utc())
            ->where('slot_start', '<', $day->addDay()->startOfDay()->utc())
            ->when($doctorId, fn ($q) => $q->where('doctor_id', $doctorId))
            ->orderBy('slot_start')
            ->orderBy('id')
            ->get()
            ->map(fn (Appointment $a) => $this->present($a));
    }

    /** The booking screen. It shows today's list too, so reception never sees a false "0 appointments". */
    public function create(Request $request): Response
    {
        Gate::authorize('create', Appointment::class);

        $id = filter_var($request->query('patient_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $patient = $id ? Patient::query()->whereNull('merged_into_id')->find($id) : null;

        $day = SlotGenerator::localDay(now());
        $user = $request->user();
        $doctorId = AppointmentPolicy::seesOwnOnly($user) ? $user->id : null;

        return $this->page($request, $day->format('Y-m-d'), $doctorId ? (string) $doctorId : '', $this->dayRows($day, $doctorId)->all(), $patient);
    }

    /** GET /appointments/slots?doctor_id&date */
    public function slots(SlotsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Appointment::class);

        $user = $request->user();
        $doctorId = $request->integer('doctor_id');
        $branchId = $this->branches->currentBranchId($user, $request);

        if (AppointmentPolicy::seesOwnOnly($user) && $doctorId !== $user->id) {
            abort(403);
        }

        $branchIds = $this->branches->branchIds($user);
        if ($request->filled('patient_id')) {
            $patient = Patient::query()->whereNull('merged_into_id')->find($request->integer('patient_id'));
            if (! $patient) {
                throw ValidationException::withMessages(['patient_id' => 'Select a patient registered at your branch.']);
            }
            $branchId = (int) $patient->branch_id;
            $branchIds = [$branchId];
        }

        if ($this->doctors->find($branchIds, $doctorId) === null) {
            throw ValidationException::withMessages(['doctor_id' => 'Choose a doctor who works in this branch.']);
        }

        $tz = SlotGenerator::timezone();

        return response()->json([
            'doctor_id' => (string) $doctorId,
            'date' => $request->string('date')->toString(),
            'timezone' => $tz,
            'slots' => $this->slots->forDoctorOnDate($doctorId, $request->string('date')->toString(), $branchId)
                ->map(fn (Slot $slot) => [
                    'start' => $slot->start->setTimezone($tz)->toIso8601String(),
                    'end' => $slot->end->setTimezone($tz)->toIso8601String(),
                    'status' => $slot->status,
                ])->values(),
        ]);
    }

    public function store(StoreAppointmentRequest $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', Appointment::class);

        try {
            $appointment = $this->appointments->book(
                $request->user(),
                $request->integer('patient_id'),
                $request->integer('doctor_id'),
                $request->slotStart(),
                $request->visitType(),
                $request->allowSameDayRepeat(),
                $request->validated('notes'),
            );
        } catch (SchedulingException $e) {
            return $this->schedulingFailure($request, $e);
        }

        return $this->saved($request, $appointment, 'Appointment booked', 201);
    }

    public function cancel(CancelAppointmentRequest $request, Appointment $appointment): JsonResponse|RedirectResponse
    {
        Gate::authorize('cancel', $appointment);

        try {
            $appointment = $this->appointments->cancel($request->user(), $appointment, $request->string('reason')->toString());
        } catch (SchedulingException $e) {
            return $this->schedulingFailure($request, $e);
        }

        return $this->saved($request, $appointment, 'Appointment cancelled');
    }

    public function reschedule(RescheduleAppointmentRequest $request, Appointment $appointment): JsonResponse|RedirectResponse
    {
        Gate::authorize('reschedule', $appointment);

        try {
            $new = $this->appointments->reschedule(
                $request->user(),
                $appointment,
                $request->slotStart(),
                $request->filled('doctor_id') ? $request->integer('doctor_id') : null,
                $request->string('reason')->toString(),
                $request->allowSameDayRepeat(),
            );
        } catch (SchedulingException $e) {
            return $this->schedulingFailure($request, $e);
        }

        return $this->saved($request, $new, 'Appointment rescheduled');
    }

    public function noShow(Request $request, Appointment $appointment): JsonResponse|RedirectResponse
    {
        Gate::authorize('markNoShow', $appointment);

        try {
            $appointment = $this->appointments->markNoShow($appointment, $request->user());
        } catch (SchedulingException $e) {
            return $this->schedulingFailure($request, $e);
        }

        if (! $request->wantsJson() && $request->boolean('return_to_desk') && $request->user()->can('queue.view')) {
            return redirect()->route('opd.desk')->with('status', 'Marked as no-show.');
        }

        return $this->saved($request, $appointment, 'Marked as no-show');
    }

    private function saved(Request $request, Appointment $appointment, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        $appointment->load(['patient', 'doctor:id,name']);

        if ($request->wantsJson()) {
            return response()->json(['message' => $message, 'data' => $this->present($appointment)], $status);
        }

        $tz = SlotGenerator::timezone();

        return redirect()
            ->route('appointments.index', [
                'date' => $appointment->slot_start->setTimezone($tz)->format('Y-m-d'),
                'doctor_id' => $appointment->doctor_id,
            ])
            ->with('status', $message.' ('.$appointment->slot_start->setTimezone($tz)->format('d M, h:i A').').');
    }

    /**
     * @param  list<array<string, mixed>>  $appointments
     */
    private function page(Request $request, string $date, string $doctorId, array $appointments, ?Patient $patient = null): Response
    {
        $user = $request->user();
        $doctors = $this->doctors->list($this->branches->branchIds($user));

        if (AppointmentPolicy::seesOwnOnly($user)) {
            $doctors = $doctors->where('id', $user->id);
        }

        $tz = SlotGenerator::timezone();

        return Inertia::render('hms/reception/BookAppointment', [
            'date' => $date,
            'today' => SlotGenerator::localDay(now())->format('Y-m-d'),
            'max_date' => SlotGenerator::localDay(now())->addDays((int) config('hms.booking_horizon_days', 90))->format('Y-m-d'),
            'timezone' => $tz,
            'doctor_id' => $doctorId,
            'doctors' => $doctors->map(fn (User $d) => DoctorDirectory::option($d))->values(),
            'appointments' => $appointments,
            'patient' => $patient ? app(PatientPresenter::class)->searchItem($patient) : null,
            'no_show_grace_minutes' => AppointmentService::graceMinutes(),
            'status' => $request->session()->get('status'),
            'endpoints' => [
                'list' => route('appointments.index'),
                'slots' => route('appointments.slots'),
                'book' => route('appointments.store'),
                'cancel' => url('/appointments/{appointment}/cancel'),
                'reschedule' => url('/appointments/{appointment}/reschedule'),
                'no_show' => url('/appointments/{appointment}/no-show'),
                'patient_search' => Route::has('patients.search') ? route('patients.search') : url('/patients/search'),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Appointment $a): array
    {
        $tz = SlotGenerator::timezone();
        /** @var Patient $patient */
        $patient = $a->patient;

        return [
            'id' => (string) $a->id,
            'slot_start' => $a->slot_start->setTimezone($tz)->toIso8601String(),
            'slot_end' => $a->slot_end->setTimezone($tz)->toIso8601String(),
            'patient' => [
                'id' => (string) $patient->id,
                'uhid' => $patient->uhid,
                'full_name' => $patient->name,
                'sex' => $patient->gender->value,
                'age_label' => $this->ageLabel($patient),
            ],
            'doctor' => ['id' => (string) $a->doctor_id, 'name' => $a->doctor?->name ?? ''],
            'visit_type' => $a->visit_type->value,
            'status' => $a->status->value,
            'is_overdue' => AppointmentService::isOverdue($a),
            // Booked by the patient on the patient portal: Reception sees an "Online" pill.
            'booked_online' => $a->bookedOnline(),
        ];
    }

    private function ageLabel(Patient $patient): string
    {
        if ($patient->dob !== null) {
            $years = (int) $patient->dob->diffInYears(now());

            return $years >= 1 ? "{$years} y" : (int) $patient->dob->diffInMonths(now()).' m';
        }

        return $patient->age_years_approx !== null ? "~{$patient->age_years_approx} y" : '';
    }
}
