<?php

namespace Tests\Feature\PatientPortal;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Patient;
use App\Models\PatientAccount;
use App\Models\User;
use App\Services\PatientPortal\Sms\FakeSmsSender;
use App\Services\PatientPortal\Sms\SmsSender;
use App\Services\Patients\PatientRegistrationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

/**
 * Synthetic setup for the patient portal tests.
 *
 * Calendar (from SchedulingFixtures): now is Tue 2026-12-15 09:30 IST; the
 * doctor works Wednesday 2026-12-16 09:00-10:00 IST in 15-minute slots.
 *
 * Requests run as they do in production: the branch scope fails closed for
 * anyone who is not staff (no CLI exemption), so the portal must find its
 * data through explicit ownership checks, never through the scope.
 */
trait PortalFixtures
{
    public Branch $branch;

    public User $doctor;

    public User $reception;

    public function setUpPortal(): void
    {
        config(['hms.sms.driver' => 'fake']);
        Storage::fake('local');
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse(F::NOW, 'UTC'));

        $this->branch = F::branch();
        $this->doctor = F::doctor();
        $this->doctor->forceFill([
            'name' => 'Dr. Kavya Iyer',
            'department_id' => Department::query()->firstOrCreate(['name' => 'General Medicine'])->id,
        ])->save();
        $this->reception = F::user('receptionist');
        F::schedule($this->doctor);

        // Behave like a web server, not the CLI: no branch-scope exemption for anonymous or patient requests.
        // (CSRF checking would then switch on too; like every other feature test, these do not send tokens.)
        (fn () => $this->isRunningInConsole = false)->call($this->app);
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    public function fakeSms(): FakeSmsSender
    {
        $sender = app(SmsSender::class);
        expect($sender)->toBeInstanceOf(FakeSmsSender::class);

        return $sender;
    }

    /** The 6-digit code in the newest test SMS to a mobile. */
    public function codeFor(string $mobile): string
    {
        $message = (string) $this->fakeSms()->latestFor($mobile);
        expect(preg_match('/\b(\d{6})\b/', $message, $m))->toBe(1);

        return $m[1];
    }

    /** Ask for a code and enter it (the real HTTP flow). */
    public function verifyMobile(string $mobile): void
    {
        $this->post('/patient/sign-in', ['mobile' => $mobile])->assertRedirect('/patient/sign-in/code');
        $this->post('/patient/sign-in/code', ['code' => $this->codeFor($mobile)])->assertSessionHasNoErrors();
    }

    /** Sign up a new patient through the real HTTP flow and return the account (left signed in). */
    public function signUp(string $mobile, string $name, string $dob, string $gender = 'female'): PatientAccount
    {
        $this->verifyMobile($mobile);
        $this->post('/patient/sign-up', [
            'name' => $name, 'dob' => $dob, 'gender' => $gender, 'own_details' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect('/patient');

        return PatientAccount::query()->where('mobile', $mobile)->firstOrFail();
    }

    /** Sign the browser session in as this account without SMS (for tests about other things). */
    public function signInAs(PatientAccount $account): void
    {
        Auth::guard('web')->logout();
        Auth::guard('patient')->login($account);
    }

    public function signOutPatient(): void
    {
        $this->post('/patient/sign-out');
    }

    /** An existing patient registered at the desk by Reception. */
    public function deskPatient(string $name, string $dob, string $gender, string $mobile): Patient
    {
        return app(PatientRegistrationService::class)->register([
            'name' => $name, 'dob' => $dob, 'gender' => $gender, 'mobile' => $mobile, 'branch_id' => $this->branch->id,
        ], $this->reception);
    }
}
