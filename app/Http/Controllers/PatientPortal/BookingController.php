<?php

namespace App\Http\Controllers\PatientPortal;

use App\Enums\EncounterStatus;
use App\Enums\PatientLinkStatus;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\PatientAccount;
use App\Models\PatientAccountLink;
use App\Models\User;
use App\Services\PatientPortal\PortalAccountService;
use App\Services\PatientPortal\PortalDoctorDirectory;
use App\Services\PatientPortal\PortalSession;
use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\SchedulingException;
use App\Services\Scheduling\Slot;
use App\Services\Scheduling\SlotGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Online booking: choose a doctor -> pick a time -> review and confirm.
 *
 * Availability is Reception's (SlotGenerator) and the booking goes through
 * AppointmentService::bookOnline, which re-validates the slot on the server and
 * shares the `slot_lock` guard with staff bookings. A slot taken in the meantime
 * sends the patient back to the times, freshly loaded, with a clear message.
 */
class BookingController extends Controller
{
    public function __construct(
        private readonly PortalDoctorDirectory $directory,
        private readonly PortalAccountService $accounts,
        private readonly SlotGenerator $slots,
    ) {}

    public function doctors(Request $request): Response
    {
        $valid = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'specialty' => ['nullable', 'integer', 'min:1'],
            'branch' => ['nullable', 'integer', 'min:1'],
        ]);

        return Inertia::render('patient/book/ChooseDoctor', [
            'filters' => [
                'q' => (string) ($valid['q'] ?? ''),
                'specialty' => isset($valid['specialty']) ? (string) $valid['specialty'] : '',
                'branch' => isset($valid['branch']) ? (string) $valid['branch'] : '',
            ],
            'options' => $this->directory->filters(),
            'doctors' => $this->directory->search(
                $valid['q'] ?? null,
                isset($valid['specialty']) ? (int) $valid['specialty'] : null,
                isset($valid['branch']) ? (int) $valid['branch'] : null,
            ),
            'search_days' => PortalDoctorDirectory::searchDays(),
            'notice' => $this->bookingNotice($this->account(), null),
        ]);
    }

    public function times(Request $request, int $doctor): Response
    {
        [$doctorUser, $branch] = $this->pair($doctor, $request->integer('branch'));
        $date = $request->string('date')->toString();
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;

        return Inertia::render('patient/book/PickTime', [
            'doctor' => $this->directory->present($doctorUser, $branch),
            ...$this->directory->times($doctorUser, $branch, $date),
            'search_days' => PortalDoctorDirectory::searchDays(),
            'conflict' => $request->session()->get('conflict'),
        ]);
    }

    public function review(Request $request, int $doctor): Response|RedirectResponse
    {
        $account = $this->account();
        [$doctorUser, $branch] = $this->pair($doctor, $request->integer('branch'));
        $start = $this->parseStart($request->string('start')->toString());
        $slot = $start !== null ? $this->slots->find($doctorUser->id, $start, $branch->id) : null;

        if ($slot === null || $slot->status !== Slot::FREE) {
            return $this->backToTimes($doctorUser->id, $branch->id, $start, $slot?->status === Slot::TAKEN
                ? 'Sorry, that time was just booked by someone else. Please choose another time.'
                : 'That time is no longer available. Please choose another time.');
        }

        $link = $this->accounts->linkIn($account, $branch->id);
        $patient = $link?->isActive() ? Patient::acrossBranches()->find($link->patient_id) : null;
        $tz = SlotGenerator::timezone();
        $local = $slot->start->setTimezone($tz);

        return Inertia::render('patient/book/Review', [
            'doctor' => $this->directory->present($doctorUser, $branch),
            'slot' => [
                'start' => $local->toIso8601String(),
                'date_label' => $local->format('l, j F Y'),
                'time_label' => $local->format('g:i A'),
            ],
            'patient' => $patient ? ['name' => $patient->name, 'uhid' => $patient->uhid] : null,
            'visit_type' => $patient && Encounter::acrossBranches()->where('patient_id', $patient->id)->where('doctor_id', $doctorUser->id)
                ->where('status', EncounterStatus::Completed->value)->exists() ? 'Follow-up visit' : 'New visit',
            'notice' => $this->bookingNotice($account, $link),
            'new_branch' => $link === null,
        ]);
    }

    public function store(Request $request, AppointmentService $appointments): RedirectResponse
    {
        $account = $this->account();
        $valid = $request->validate([
            'doctor_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer'],
            'slot_start' => ['required', 'string', 'max:40'],
        ]);
        [$doctorUser, $branch] = $this->pair((int) $valid['doctor_id'], (int) $valid['branch_id']);
        $start = $this->parseStart((string) $valid['slot_start']);
        if ($start === null) {
            throw ValidationException::withMessages(['slot_start' => 'Choose a time first.']);
        }

        // First booking at this branch: register here (new record, or Reception checks it first).
        $link = $this->accounts->enroll($account, $branch->id);
        if (! $link->isActive()) {
            return back()->with('status', $this->bookingNotice($account, $link) ?? 'Reception needs to confirm your details first.');
        }

        try {
            $appointment = $appointments->bookOnline($account, (int) $link->patient_id, $doctorUser->id, $start);
        } catch (SchedulingException $e) {
            if ($e->status === 409) {
                return $this->backToTimes($doctorUser->id, $branch->id, $start, 'Sorry, that time was just booked by someone else. Here are the times still free.');
            }

            throw ValidationException::withMessages(['slot_start' => $e->getMessage()]);
        }

        return redirect()->route('patient.appointments.show', $appointment->id)->with('booked', true);
    }

    /**
     * Why booking is not possible yet, in plain words, or null when it is.
     * With a link: that branch's state. Without: the account's overall state.
     */
    private function bookingNotice(PatientAccount $account, ?PatientAccountLink $link): ?string
    {
        $status = $link?->status;
        if ($link === null) {
            $statuses = PatientAccountLink::acrossBranches()->where('patient_account_id', $account->id)->pluck('status');
            if ($statuses->contains(PatientLinkStatus::Active)) {
                return null;
            }
            $status = $statuses->contains(PatientLinkStatus::Pending) ? PatientLinkStatus::Pending : ($statuses->first() ?? null);
        }

        $phone = (string) config('hms.patient_portal.help_phone');

        return match ($status) {
            PatientLinkStatus::Pending => "Reception is confirming your details. You can look at doctors and times now, and book once they confirm (usually within one working day). Need it sooner? Call {$phone}.",
            PatientLinkStatus::Rejected => "We could not confirm your details online. Please call {$phone} or visit Reception to book.",
            default => null,
        };
    }

    /** @return array{0: User, 1: Branch} */
    private function pair(int $doctorId, int $branchId)
    {
        return $this->directory->find($doctorId, $branchId) ?? abort(404);
    }

    private function parseStart(string $value): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function backToTimes(int $doctorId, int $branchId, ?CarbonImmutable $start, string $message): RedirectResponse
    {
        return redirect()->route('patient.book.times', array_filter([
            'doctor' => $doctorId,
            'branch' => $branchId,
            'date' => $start?->setTimezone(SlotGenerator::timezone())->format('Y-m-d'),
        ]))->with('conflict', $message);
    }

    private function account(): PatientAccount
    {
        return PortalSession::account() ?? abort(401);
    }
}
