<?php

namespace App\Http\Controllers\Scheduling;

use App\Http\Controllers\Controller;
use App\Http\Requests\Scheduling\DoctorScheduleRequest;
use App\Models\DoctorSchedule;
use App\Models\User;
use App\Services\Rbac\BranchContext;
use App\Services\Scheduling\DoctorDirectory;
use App\Services\Scheduling\DoctorScheduleService;
use App\Services\Scheduling\SchedulingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin editor for doctors' weekly windows (`users.manage`). Every write is audited.
 * Schedules of other branches are a 404 (branch scope).
 */
class DoctorScheduleController extends Controller
{
    use RespondsToSchedulingErrors;

    public function __construct(
        private readonly DoctorScheduleService $schedules,
        private readonly DoctorDirectory $doctors,
        private readonly BranchContext $branches,
    ) {}

    public function index(Request $request): JsonResponse|Response
    {
        Gate::authorize('viewAny', DoctorSchedule::class);

        $doctors = $this->doctors->list($this->branches->branchIds($request->user()));
        $rows = DoctorSchedule::query()
            ->whereIn('doctor_id', $doctors->modelKeys())
            ->orderBy('doctor_id')
            ->orderBy('weekday')
            ->orderBy('start_time')
            ->get()
            ->map(fn (DoctorSchedule $s) => $this->present($s))
            ->values();

        if ($request->wantsJson()) {
            return response()->json(['data' => $rows]);
        }

        return Inertia::render('hms/admin/DoctorSchedules', [
            'doctors' => $doctors->map(fn (User $d) => DoctorDirectory::option($d))->values(),
            'schedules' => $rows,
            'status' => $request->session()->get('status'),
            'endpoints' => [
                'store' => route('admin.doctor-schedules.store'),
                'update' => url('/admin/doctor-schedules/{schedule}'),
                'deactivate' => url('/admin/doctor-schedules/{schedule}/deactivate'),
            ],
        ]);
    }

    public function store(DoctorScheduleRequest $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', DoctorSchedule::class);

        $branchId = $this->branches->currentBranchId($request->user(), $request);
        $doctor = $branchId === null ? null : $this->doctors->find([$branchId], $request->integer('doctor_id'));
        if ($doctor === null) {
            throw ValidationException::withMessages(['doctor_id' => 'Choose a doctor who works in this branch.']);
        }

        try {
            $schedule = $this->schedules->create(
                $request->user(),
                $branchId,
                $doctor,
                $request->safe()->except('doctor_id'),
            );
        } catch (SchedulingException $e) {
            return $this->schedulingFailure($request, $e);
        }

        return $this->saved($request, $schedule, 'Schedule added.', 201);
    }

    public function update(DoctorScheduleRequest $request, DoctorSchedule $doctorSchedule): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $doctorSchedule);

        try {
            $schedule = $this->schedules->update($request->user(), $doctorSchedule, $request->safe()->except('doctor_id'));
        } catch (SchedulingException $e) {
            return $this->schedulingFailure($request, $e);
        }

        return $this->saved($request, $schedule, 'Schedule updated.');
    }

    public function deactivate(Request $request, DoctorSchedule $doctorSchedule): JsonResponse|RedirectResponse
    {
        Gate::authorize('deactivate', $doctorSchedule);

        $schedule = $this->schedules->deactivate($request->user(), $doctorSchedule);

        return $this->saved($request, $schedule, 'Schedule deactivated. Existing appointments were not changed.');
    }

    private function saved(Request $request, DoctorSchedule $schedule, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['message' => $message, 'data' => $this->present($schedule)], $status);
        }

        return redirect()->route('admin.doctor-schedules.index')->with('status', $message);
    }

    /** @return array<string, mixed> */
    private function present(DoctorSchedule $s): array
    {
        return [
            'id' => (string) $s->id,
            'doctor_id' => (string) $s->doctor_id,
            'weekday' => $s->weekday,
            'start_time' => substr($s->start_time, 0, 5),
            'end_time' => substr($s->end_time, 0, 5),
            'slot_minutes' => $s->slot_minutes,
            'valid_from' => $s->valid_from?->format('Y-m-d'),
            'valid_to' => $s->valid_to?->format('Y-m-d'),
            'is_active' => $s->is_active,
        ];
    }
}
