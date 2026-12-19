<?php

namespace App\Http\Controllers\PatientPortal;

use App\Enums\PatientLinkStatus;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\PatientAccount;
use App\Models\PatientAccountLink;
use App\Services\PatientPortal\PortalRecords;
use App\Services\PatientPortal\PortalSession;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The patient's own pages: dashboard, appointments, released documents, bills
 * and profile. Every read goes through PortalRecords, which only ever returns
 * records of the patient records this account is actively linked to.
 */
class PortalController extends Controller
{
    public function __construct(private readonly PortalRecords $records) {}

    public function dashboard(Request $request): Response
    {
        $account = $this->account();
        $appointments = $this->records->appointments($account);
        $bills = $this->records->bills($account);

        return Inertia::render('patient/Dashboard', [
            'first_name' => self::firstName($account),
            'next_appointment' => $appointments['upcoming'][0] ?? null,
            'links' => $this->links($account),
            'counts' => [
                'upcoming' => count($appointments['upcoming']),
                'documents' => count($this->records->prescriptions($account)) + count($this->records->labReports($account)),
                'outstanding_paise' => $bills['outstanding_paise'],
            ],
        ]);
    }

    public function appointments(): Response
    {
        $account = $this->account();

        return Inertia::render('patient/Appointments', [
            ...$this->records->appointments($account),
            'links' => $this->links($account),
        ]);
    }

    public function appointment(Request $request, int $appointment): Response
    {
        return Inertia::render('patient/AppointmentShow', [
            'appointment' => $this->records->appointment($this->account(), $appointment),
            'just_booked' => (bool) $request->session()->get('booked', false),
            'help_phone' => (string) config('hms.patient_portal.help_phone'),
        ]);
    }

    public function records(): Response
    {
        $account = $this->account();

        return Inertia::render('patient/Records', [
            'prescriptions' => $this->records->prescriptions($account),
            'lab_reports' => $this->records->labReports($account),
            'links' => $this->links($account),
        ]);
    }

    public function bills(): Response
    {
        $account = $this->account();

        return Inertia::render('patient/Bills', [...$this->records->bills($account), 'links' => $this->links($account)]);
    }

    public function profile(): Response
    {
        $account = $this->account();
        $active = collect($this->links($account))->where('status', PatientLinkStatus::Active->value);

        return Inertia::render('patient/Profile', [
            'name' => $active->first()['name'] ?? $account->name,
            'mobile' => '+91 '.substr($account->mobile, 0, 5).' '.substr($account->mobile, 5),
            'mobile_verified_at' => $account->mobile_verified_at->setTimezone((string) config('hms.hospital_timezone'))->format('j M Y'),
            'links' => $this->links($account),
        ]);
    }

    /**
     * The account's branches and where each stands. Names and UHIDs only for active links.
     *
     * @return list<array{branch: string, status: string, uhid: string|null, name: string|null}>
     */
    private function links(PatientAccount $account): array
    {
        $links = PatientAccountLink::acrossBranches()->where('patient_account_id', $account->id)->orderBy('id')->get();
        $branches = Branch::query()->whereIn('id', $links->pluck('branch_id'))->pluck('name', 'id');
        $patients = Patient::acrossBranches()->whereIn('id', $links->where('status', PatientLinkStatus::Active)->pluck('patient_id')->filter())->get(['id', 'uhid', 'name'])->keyBy('id');

        return $links->map(function (PatientAccountLink $link) use ($branches, $patients) {
            $patient = $link->isActive() ? $patients->get($link->patient_id) : null;

            return [
                'branch' => (string) ($branches[$link->branch_id] ?? ''),
                'status' => $link->status->value,
                'uhid' => $patient?->uhid,
                'name' => $patient?->name,
            ];
        })->values()->all();
    }

    public static function firstName(PatientAccount $account): string
    {
        $first = strtok(trim($account->name), ' ');

        return $first === false ? '' : $first;
    }

    private function account(): PatientAccount
    {
        return PortalSession::account() ?? abort(401);
    }
}
