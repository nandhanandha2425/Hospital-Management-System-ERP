<?php

namespace App\Http\Controllers\Patients;

use App\Enums\PatientLinkStatus;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\PatientAccountLink;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\PatientPortal\SignupReviewService;
use App\Services\Patients\MobileNumber;
use App\Services\Patients\PatientAge;
use App\Services\Patients\PatientPresenter;
use App\Services\Scheduling\SlotGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Reception's queue of online sign-ups that resembled an existing record.
 * Routes carry `can:patients.portal.verify`; PatientAccountLink is branch-scoped,
 * so another branch's sign-up is a 404. Opening one is audited.
 */
class OnlineSignupController extends Controller
{
    public function __construct(private readonly SignupReviewService $reviews) {}

    public function index(Request $request): Response
    {
        $tz = SlotGenerator::timezone();
        $pending = PatientAccountLink::query()
            ->where('status', PatientLinkStatus::Pending->value)
            ->with('account')
            ->orderBy('created_at')
            ->limit(200)
            ->get();
        $branches = Branch::query()->whereIn('id', $pending->pluck('branch_id'))->pluck('name', 'id');

        return Inertia::render('hms/reception/OnlineSignups', [
            'signups' => $pending->map(fn (PatientAccountLink $link) => [
                'id' => (string) $link->id,
                'name' => $link->account->name,
                'age_label' => PatientAge::label($link->account->dob, null),
                'gender' => $link->account->gender->value,
                'mobile_masked' => MobileNumber::mask($link->account->mobile),
                'branch' => (string) ($branches[$link->branch_id] ?? ''),
                'signed_up_at' => $link->created_at->setTimezone($tz)->format('d M Y, g:i A'),
                'matches' => count($link->candidate_patient_ids ?? []),
            ])->values(),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function show(Request $request, PatientAccountLink $link, AuditLogger $audit, PatientPresenter $presenter): Response
    {
        $tz = SlotGenerator::timezone();
        $account = $link->account()->firstOrFail();
        $candidates = $link->isPending() ? $this->reviews->candidates($link) : [];
        $lastVisits = Encounter::acrossBranches()->whereIn('patient_id', array_map(fn (Patient $p) => $p->id, $candidates))
            ->groupBy('patient_id')->selectRaw('patient_id, max(token_date) as last_visit')->pluck('last_visit', 'patient_id');
        $linkedElsewhere = PatientAccountLink::acrossBranches()->whereIn('patient_id', array_map(fn (Patient $p) => $p->id, $candidates))->pluck('patient_id')->all();

        $audit->record('patient_portal.signup_viewed', $link, metadata: [
            'patient_account_id' => (int) $link->patient_account_id,
            'candidate_count' => count($candidates),
        ]);

        return Inertia::render('hms/reception/OnlineSignupShow', [
            'signup' => [
                'id' => (string) $link->id,
                'status' => $link->status->value,
                'name' => $account->name,
                'dob' => $account->dob->format('d M Y'),
                'age_label' => PatientAge::label($account->dob, null),
                'gender' => $account->gender->value,
                // Reception calls the patient to confirm who they are.
                'mobile' => $account->mobile,
                'branch' => (string) Branch::query()->whereKey($link->branch_id)->value('name'),
                'signed_up_at' => $link->created_at->setTimezone($tz)->format('d M Y, g:i A'),
                'reviewed_by' => $link->reviewed_by ? (string) User::query()->whereKey($link->reviewed_by)->value('name') : null,
                'outcome' => $link->outcome,
            ],
            'candidates' => array_map(fn (Patient $p) => [
                ...$presenter->searchItem($p),
                'id' => (string) $p->id,
                'mobile_matches' => $p->mobile === $account->mobile,
                'last_visit' => isset($lastVisits[$p->id]) ? substr((string) $lastVisits[$p->id], 0, 10) : null,
                'linked_to_other_account' => in_array($p->id, $linkedElsewhere, false),
            ], $candidates),
            'min_reason' => SignupReviewService::MIN_REASON,
        ]);
    }

    public function link(Request $request, PatientAccountLink $link): RedirectResponse
    {
        $valid = $request->validate(['patient_id' => ['required', 'integer']]);
        $this->reviews->linkExisting($request->user(), $link, (int) $valid['patient_id']);

        return redirect()->route('patients.online-signups.index')->with('status', 'Linked. The patient can now book and see their records online.');
    }

    public function createRecord(Request $request, PatientAccountLink $link): RedirectResponse
    {
        $valid = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->reviews->createNewRecord($request->user(), $link, (string) $valid['reason']);

        return redirect()->route('patients.online-signups.index')->with('status', 'New patient record created and linked.');
    }

    public function reject(Request $request, PatientAccountLink $link): RedirectResponse
    {
        $valid = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->reviews->reject($request->user(), $link, (string) $valid['reason']);

        return redirect()->route('patients.online-signups.index')->with('status', 'Sign-up not linked. The patient is asked to contact Reception.');
    }
}
