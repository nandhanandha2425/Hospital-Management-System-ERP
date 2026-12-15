<?php

namespace App\Http\Controllers\Opd;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Encounter;
use App\Models\User;
use App\Policies\EncounterPolicy;
use App\Services\Opd\DoctorDirectory;
use App\Services\Opd\OpdClock;
use App\Services\Opd\QueueFingerprint;
use App\Services\Opd\QueuePresenter;
use App\Services\Opd\QueueService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET  /opd/desk         reception OPD desk: today's appointments for one doctor + all queues
 * POST /opd/desk/doctor  remember the desk's selected doctor (partial reload follows the redirect)
 * GET  /opd/queue        the signed-in doctor's own queue
 * GET  /opd/queue.json   cheap polling endpoint (ETag / If-None-Match, or ?since=<version>)
 *
 * All behind can:queue.view; EncounterPolicy restricts doctors to their own queue.
 */
class QueueController extends OpdController
{
    private const DESK_DOCTOR_KEY = 'opd.desk.doctor_id';

    public function __construct(
        private readonly QueueService $queues,
        private readonly QueuePresenter $present,
        private readonly OpdClock $clock,
        private readonly DoctorDirectory $doctors,
    ) {}

    public function desk(Request $request): Response
    {
        Gate::authorize('viewAllQueues', Encounter::class);
        $user = $this->user($request);

        $doctors = $this->doctors->atBranches($user->branchIds());
        $wanted = (int) ($request->query('doctor_id') ?? $request->session()->get(self::DESK_DOCTOR_KEY, 0));
        $selected = $doctors->firstWhere('id', $wanted) ?? $doctors->first();
        $day = $this->clock->today();

        if (! $request->header('X-Inertia-Partial-Data')) {
            audit('opd.desk.viewed', null, null, ['doctor_count' => $doctors->count()]);
        }

        return Inertia::render('hms/reception/OpdDesk', [
            'date' => $day,
            'generated_at' => fn () => $this->present->iso($this->clock->now()),
            'doctors' => $doctors->map(fn (User $d) => $this->present->doctor($d))->values(),
            'selected_doctor_id' => $selected ? (string) $selected->getKey() : '',
            'appointments' => fn () => $selected ? $this->appointmentRows((int) $selected->getKey(), $day) : [],
            'queues' => fn () => $this->deskQueues($doctors->all(), $day),
            'reorder_reasons' => ['Medical emergency', 'Elderly or unable to wait', 'Doctor requested', 'Token entered in error'],
            'polling_interval_seconds' => $this->clock->pollSeconds(),
            'notice' => $request->session()->get('success') ?? $request->session()->get('status'),
            'can' => [
                'check_in' => $user->hasPermission('appointments.checkin'),
                'manage_queue' => $user->hasPermission('queue.manage'),
                'mark_no_show' => $user->hasPermission('appointments.edit'),
                'book_appointment' => $user->hasPermission('appointments.create'),
            ],
            'endpoints' => [
                'select_doctor' => route('opd.desk.select-doctor', [], false),
                'check_in' => $this->endpoint(['opd.checkin'], 'appointment'),
                'mark_no_show' => $this->endpoint(['appointments.no-show', 'appointments.no_show', 'appointments.noshow', 'scheduling.appointments.no-show'], 'appointment'),
                'reorder' => $this->endpoint(['opd.encounters.reorder'], 'encounter'),
                'cancel' => $this->endpoint(['opd.encounters.cancel'], 'encounter'),
                'walk_in' => route('opd.walk-ins.create', [], false),
                'walk_in_store' => route('opd.walk-ins.store', [], false),
                'patient_search' => $this->endpoint(['patients.search']),
                'book_appointment' => $this->endpoint(['appointments.create', 'appointments.book', 'scheduling.appointments.create']),
                'poll' => route('opd.queue.poll', ['desk' => 1], false),
            ],
        ]);
    }

    public function selectDoctor(Request $request): RedirectResponse
    {
        Gate::authorize('viewAllQueues', Encounter::class);
        $request->validate(['doctor_id' => ['required', 'integer', 'min:1']]);

        $doctor = $this->doctors->find($request->integer('doctor_id'), $this->user($request)->branchIds());
        abort_if($doctor === null, 404);
        $request->session()->put(self::DESK_DOCTOR_KEY, (int) $doctor->getKey());

        return redirect()->route('opd.desk');
    }

    public function doctorQueue(Request $request): Response
    {
        $user = $this->user($request);
        abort_unless($user->hasRole('doctor'), 403, 'The queue page is for doctors.');
        abort_if($request->filled('doctor_id') && (int) $request->query('doctor_id') !== (int) $user->getKey(), 403);
        Gate::authorize('viewQueueOf', [Encounter::class, $user]);

        if (! $request->header('X-Inertia-Partial-Data')) {
            audit('opd.queue.viewed', null, null, ['doctor_id' => (int) $user->getKey()]);
        }

        return Inertia::render('hms/doctor/Queue', [
            'doctor' => $this->present->doctor($user),
            'generated_at' => fn () => $this->present->iso($this->clock->now()),
            'queue' => fn () => $this->doctorEntries($user),
            'polling_interval_seconds' => $this->clock->pollSeconds(),
            'notice' => $request->session()->get('success'),
            'endpoints' => [
                'call_in' => $this->endpoint(['opd.encounters.call-in'], 'encounter'),
                'open' => $this->endpoint(['consultations.open'], 'encounter'),
                'poll' => route('opd.queue.poll', [], false),
            ],
        ]);
    }

    public function poll(Request $request, QueueFingerprint $fingerprint): JsonResponse|HttpResponse
    {
        $user = $this->user($request);
        $request->validate([
            'doctor_id' => ['nullable', 'integer', 'min:1'],
            'since' => ['nullable', 'string', 'max:64'],
        ]);
        $restricted = EncounterPolicy::restrictedToOwnQueue($user);

        if ($request->filled('doctor_id')) {
            $doctorId = $request->integer('doctor_id');
            abort_if($restricted && $doctorId !== (int) $user->getKey(), 403);
            $doctor = $doctorId === (int) $user->getKey() ? $user : $this->doctors->find($doctorId, $user->branchIds());
            abort_if($doctor === null, 404);
            Gate::authorize('viewQueueOf', [Encounter::class, $doctor]);
            $doctorIds = [(int) $doctor->getKey()];
        } elseif ($restricted) {
            Gate::authorize('viewQueueOf', [Encounter::class, $user]);
            $doctorIds = [(int) $user->getKey()];
        } else {
            Gate::authorize('viewAllQueues', Encounter::class);
            $doctorIds = $this->doctors->atBranches($user->branchIds())->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $now = $this->clock->now();
        $day = $now->toDateString();
        $withAppointments = $request->boolean('desk') && ! $restricted;
        $version = $fingerprint->version($doctorIds, $day, $now, $withAppointments);

        $headers = ['Cache-Control' => 'private, no-cache', 'Vary' => 'Cookie'];
        $notModified = response('', 304, $headers)->setEtag($version);
        if ($request->query('since') === $version || $notModified->isNotModified($request)) {
            return $notModified;
        }

        $entries = [];
        foreach ($this->queues->forDoctors($doctorIds, $day) as $queue) {
            foreach ($queue->values() as $i => $encounter) {
                $entries[] = $this->present->pollEntry($encounter, $now, $i + 1);
            }
        }

        return response()->json([
            'version' => $version,
            'date' => $day,
            'generated_at' => $this->present->iso($now),
            'poll_after_seconds' => $this->clock->pollSeconds(),
            'entries' => $entries,
        ], 200, $headers)->setEtag($version);
    }

    /** @return list<array<string, mixed>> */
    private function doctorEntries(User $doctor): array
    {
        $now = $this->clock->now();
        $queue = $this->queues->forDoctor($doctor, $now->toDateString());
        $queue->load(['vitals.recorder']);

        return $queue->map(fn (Encounter $e) => $this->present->entry($e, $now, withVitals: true))->values()->all();
    }

    /**
     * @param  list<User>  $doctors
     * @return list<array<string, mixed>>
     */
    private function deskQueues(array $doctors, string $day): array
    {
        $now = $this->clock->now();
        $byDoctor = $this->queues->forDoctors(array_map(fn (User $d) => (int) $d->getKey(), $doctors), $day);

        return array_map(function (User $doctor) use ($byDoctor, $now) {
            $queue = $byDoctor->get((int) $doctor->getKey(), collect());

            return [
                'doctor' => $this->present->doctor($doctor),
                'entries' => $queue->map(fn (Encounter $e) => $this->present->entry($e, $now))->values()->all(),
                'summary' => $this->present->summary($queue, $now),
            ];
        }, $doctors);
    }

    /** @return list<array<string, mixed>> */
    private function appointmentRows(int $doctorId, string $day): array
    {
        [$from, $to] = $this->clock->dayBoundsUtc($day);
        $now = CarbonImmutable::now();

        return Appointment::query()
            ->with(['patient', 'encounter'])
            ->where('doctor_id', $doctorId)
            ->where('slot_start', '>=', $from)
            ->where('slot_start', '<', $to)
            ->whereIn('status', [AppointmentStatus::Booked->value, AppointmentStatus::CheckedIn->value, AppointmentStatus::NoShow->value, AppointmentStatus::Completed->value])
            ->orderBy('slot_start')
            ->get()
            ->map(fn (Appointment $a) => $this->present->appointmentRow($a, $a->encounter, $now))
            ->values()
            ->all();
    }
}
