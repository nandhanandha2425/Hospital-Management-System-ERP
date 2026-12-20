<?php

namespace App\Http\Controllers\PatientPortal;

use App\Enums\PatientLinkStatus;
use App\Http\Controllers\Controller;
use App\Models\PatientAccount;
use App\Models\PatientLoginCode;
use App\Providers\PatientPortalServiceProvider;
use App\Services\PatientPortal\LoginCodeException;
use App\Services\PatientPortal\LoginCodeService;
use App\Services\PatientPortal\PortalAccountService;
use App\Services\PatientPortal\PortalSession;
use App\Services\Patients\MobileNumber;
use App\Services\Patients\PatientAge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Patient sign-in and sign-up by mobile number and a one-time SMS code.
 *
 * 1. Mobile number -> a code is sent (always the same answer, so the page never
 *    reveals whether a number has an account).
 * 2. Code -> an existing account is signed in; a new number goes on to step 3.
 * 3. Name, date of birth, gender and branch -> account, then a new patient record
 *    and UHID, or Reception verification when it resembles an existing record.
 */
class SignInController extends Controller
{
    public function __construct(
        private readonly LoginCodeService $codes,
        private readonly PortalSession $session,
        private readonly PortalAccountService $accounts,
    ) {}

    public function show(Request $request): Response
    {
        return Inertia::render('patient/SignIn', [
            'sms_available' => $this->codes->smsAvailable(),
            'mobile' => '',
        ]);
    }

    public function sendCode(Request $request): RedirectResponse
    {
        $mobile = $this->mobileFrom($request);

        try {
            $this->codes->send($mobile, $request->ip());
        } catch (LoginCodeException $e) {
            if ($e->reason !== LoginCodeException::WAIT) {
                throw ValidationException::withMessages(['mobile' => $e->getMessage()]);
            }

            // A code went to this number moments ago: let them enter it.
            $request->session()->put(PortalSession::PENDING_MOBILE, $mobile);

            return redirect()->route('patient.verify')->with('status', 'We sent you a code a moment ago. Enter it below.');
        }

        $request->session()->put(PortalSession::PENDING_MOBILE, $mobile);

        return redirect()->route('patient.verify');
    }

    public function showVerify(Request $request): Response|RedirectResponse
    {
        $mobile = $this->pendingMobile($request);
        if ($mobile === null) {
            return redirect()->route('patient.sign-in');
        }

        $latest = PatientLoginCode::query()->where('mobile', $mobile)->latest('id')->first();
        $resendAt = $latest?->created_at->addSeconds((int) config('hms.patient_portal.code_resend_seconds', 60));

        return Inertia::render('patient/Verify', [
            'mobile_masked' => MobileNumber::mask($mobile),
            'resend_in' => $resendAt !== null && $resendAt->isFuture() ? (int) ceil(now()->diffInSeconds($resendAt)) : 0,
            'code_minutes' => LoginCodeService::ttlMinutes(),
            'test_outbox_url' => PatientPortalServiceProvider::showsFakeOutbox() ? route('dev.sms') : null,
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $mobile = $this->pendingMobile($request);
        if ($mobile === null) {
            return redirect()->route('patient.sign-in')->with('status', 'Please enter your mobile number again.');
        }

        $request->validate(['code' => ['required', 'string', 'max:12']], ['code.required' => 'Enter the 6-digit code from the SMS.']);

        try {
            $this->codes->verify($mobile, (string) $request->input('code'));
        } catch (LoginCodeException $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }

        $request->session()->forget(PortalSession::PENDING_MOBILE);
        $account = PatientAccount::query()->where('mobile', $mobile)->first();

        if ($account === null) {
            $request->session()->put(PortalSession::VERIFIED_MOBILE, $mobile);
            $request->session()->put(PortalSession::VERIFIED_AT, now()->getTimestamp());

            return redirect()->route('patient.sign-up');
        }

        if (! $account->isActive()) {
            return redirect()->route('patient.sign-in')->with('status', 'Your online account is paused. Please call or visit Reception.');
        }

        $this->session->login($request, $account);

        return redirect()->to($this->session->intendedUrl($request));
    }

    public function resend(Request $request): RedirectResponse
    {
        $mobile = $this->pendingMobile($request);
        if ($mobile === null) {
            return redirect()->route('patient.sign-in');
        }

        try {
            $this->codes->send($mobile, $request->ip());
        } catch (LoginCodeException $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }

        return redirect()->route('patient.verify')->with('status', 'We sent you a new code.');
    }

    public function showSignUp(Request $request): Response|RedirectResponse
    {
        $mobile = $this->session->verifiedMobile($request);
        if ($mobile === null) {
            return redirect()->route('patient.sign-in')->with('status', 'Please verify your mobile number first.');
        }

        $branches = $this->accounts->branches();

        return Inertia::render('patient/SignUp', [
            'mobile_masked' => MobileNumber::mask($mobile),
            'branches' => $branches->map(fn ($b) => ['id' => (string) $b->id, 'name' => $b->name])->values(),
            'max_dob' => PatientAge::today()->subYears((int) config('hms.patient_portal.min_age_years', 18))->format('Y-m-d'),
            'min_age' => (int) config('hms.patient_portal.min_age_years', 18),
        ]);
    }

    public function signUp(Request $request): RedirectResponse
    {
        $mobile = $this->session->verifiedMobile($request);
        if ($mobile === null) {
            return redirect()->route('patient.sign-in')->with('status', 'That took too long. Please verify your mobile number again.');
        }

        [$account, $link] = $this->accounts->register($mobile, $request->only(['name', 'dob', 'gender', 'branch_id', 'own_details']));
        $this->session->login($request, $account);

        $message = match ($link->status) {
            PatientLinkStatus::Active => 'Welcome! Your account is ready.',
            PatientLinkStatus::Pending => 'Thank you. Reception will confirm your details before you can book or see your records.',
            PatientLinkStatus::Rejected => 'Please call or visit Reception to finish setting up your account.',
        };

        return redirect()->route('patient.dashboard')->with('status', $message);
    }

    public function signOut(Request $request): RedirectResponse
    {
        $this->session->logout($request);

        return redirect()->route('patient.sign-in')->with('status', 'You have signed out.');
    }

    public function help(): Response
    {
        return Inertia::render('patient/Help', [
            'signed_in' => PortalSession::account() !== null,
        ]);
    }

    private function mobileFrom(Request $request): string
    {
        $request->validate(['mobile' => ['required', 'string', 'max:20']], ['mobile.required' => 'Enter your mobile number.']);
        $mobile = MobileNumber::normalize($request->input('mobile'));

        if ($mobile === null) {
            throw ValidationException::withMessages(['mobile' => 'Enter a 10-digit Indian mobile number (it starts with 6, 7, 8 or 9).']);
        }

        return $mobile;
    }

    private function pendingMobile(Request $request): ?string
    {
        $mobile = $request->session()->get(PortalSession::PENDING_MOBILE);

        return is_string($mobile) ? $mobile : null;
    }
}
