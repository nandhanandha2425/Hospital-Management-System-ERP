<?php

use App\Enums\PatientLinkStatus;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientAccount;
use App\Models\PatientAccountLink;
use App\Models\PatientLoginCode;
use App\Providers\PatientPortalServiceProvider;
use App\Services\PatientPortal\Sms\DisabledSmsSender;
use App\Services\PatientPortal\Sms\SmsSender;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\PatientPortal\PortalFixtures;

uses(PortalFixtures::class);

beforeEach(fn () => $this->setUpPortal());

const NEW_MOBILE = '9876500142';

it('shows the sign-in page with Need help? and the help phone number', function () {
    $this->get('/patient/sign-in')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('patient/SignIn')
            ->where('sms_available', true)
            ->where('portal.help_phone', config('hms.patient_portal.help_phone'))
            ->where('portal.signed_in', false));

    $this->get('/patient/help')->assertOk()->assertInertia(fn (Assert $page) => $page->component('patient/Help'));
});

it('signs up a genuinely new patient: verified mobile, new record and UHID, signed in', function () {
    $this->post('/patient/sign-in', ['mobile' => '+91 98765 00142'])->assertRedirect('/patient/sign-in/code');

    // The code went to the fake SMS outbox with the number masked, and only its hash is stored.
    $code = $this->codeFor(NEW_MOBILE);
    expect($this->fakeSms()->messages()[0]['to'])->toBe('98XXXX0142')
        ->and(PatientLoginCode::query()->first()->code_hash)->not->toContain($code);

    $this->post('/patient/sign-in/code', ['code' => $code])->assertRedirect('/patient/sign-up');
    $this->get('/patient/sign-up')->assertOk()->assertInertia(fn (Assert $page) => $page->component('patient/SignUp')
        ->where('mobile_masked', '98XXXX0142'));

    $this->post('/patient/sign-up', ['name' => 'Asha Verma', 'dob' => '1990-05-10', 'gender' => 'female', 'own_details' => '1'])
        ->assertRedirect('/patient');

    $account = PatientAccount::query()->sole();
    $link = PatientAccountLink::acrossBranches()->sole();
    $patient = Patient::acrossBranches()->findOrFail($link->patient_id);

    expect($account->mobile)->toBe(NEW_MOBILE)
        ->and($account->mobile_verified_at)->not->toBeNull()
        ->and($link->status)->toBe(PatientLinkStatus::Active)
        ->and($link->outcome)->toBe(PatientAccountLink::OUTCOME_CREATED_NEW)
        ->and($patient->uhid)->toStartWith('BR1-')
        ->and($patient->name)->toBe('Asha Verma')
        ->and($patient->mobile)->toBe(NEW_MOBILE)
        ->and($patient->created_by)->toBeNull()
        ->and($patient->registered_via)->toBe('patient_portal')
        ->and(Auth::guard('patient')->id())->toBe($account->id)
        ->and(Auth::guard('web')->check())->toBeFalse();

    $this->get('/patient')->assertOk()->assertInertia(fn (Assert $page) => $page->component('patient/Dashboard')
        ->where('first_name', 'Asha')
        ->where('links.0.status', 'active')
        ->where('links.0.uhid', $patient->uhid)
        ->where('next_appointment', null));

    // Audit: patient actions carry the account, never a staff user id, and never the mobile number.
    $created = AuditLog::query()->where('action', 'patient.created')->sole();
    expect($created->user_id)->toBeNull()
        ->and($created->metadata['patient_account_id'])->toBe($account->id)
        ->and(AuditLog::query()->where('action', 'patient_portal.signed_in')->sole()->user_id)->toBeNull()
        ->and(AuditLog::query()->where('action', 'patient_portal.code_sent')->sole()->metadata)->toHaveKey('mobile_hash');
    expect(AuditLog::query()->get()->toJson())->not->toContain(NEW_MOBILE)->not->toContain($code);
});

it('signs a returning patient straight in with a new code, without asking for details again', function () {
    $account = $this->signUp(NEW_MOBILE, 'Asha Verma', '1990-05-10');
    $this->signOutPatient();
    expect(Auth::guard('patient')->check())->toBeFalse();

    $this->travel(2)->minutes();
    $this->post('/patient/sign-in', ['mobile' => NEW_MOBILE])->assertRedirect('/patient/sign-in/code');
    $this->post('/patient/sign-in/code', ['code' => $this->codeFor(NEW_MOBILE)])->assertRedirect('/patient');

    expect(Auth::guard('patient')->id())->toBe($account->id)
        ->and(PatientAccount::query()->count())->toBe(1)
        ->and(Patient::acrossBranches()->count())->toBe(1);
});

it('rejects a wrong code, counts down the tries and locks the code after five', function () {
    $this->post('/patient/sign-in', ['mobile' => NEW_MOBILE]);
    $right = $this->codeFor(NEW_MOBILE);
    $wrong = $right === '000000' ? '111111' : '000000';

    $this->post('/patient/sign-in/code', ['code' => $wrong])->assertSessionHasErrors(['code' => 'That code is not right. You have 4 more tries.']);
    foreach ([3, 2] as $left) {
        $this->post('/patient/sign-in/code', ['code' => $wrong])->assertSessionHasErrors(['code' => "That code is not right. You have {$left} more tries."]);
    }
    $this->post('/patient/sign-in/code', ['code' => $wrong])->assertSessionHasErrors(['code' => 'That code is not right. You have 1 more try.']);
    $this->post('/patient/sign-in/code', ['code' => $wrong])->assertSessionHasErrors(['code' => 'Too many wrong tries. Tap "Send a new code" to get another one.']);

    // Even the right code no longer works.
    $this->post('/patient/sign-in/code', ['code' => $right])->assertSessionHasErrors('code');
    expect(Auth::guard('patient')->check())->toBeFalse()
        ->and(PatientAccount::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'patient_portal.code_failed')->count())->toBe(6);
});

it('rejects an expired code, and a new code replaces the old one', function () {
    $this->post('/patient/sign-in', ['mobile' => NEW_MOBILE]);
    $old = $this->codeFor(NEW_MOBILE);

    $this->travel(11)->minutes();
    $this->post('/patient/sign-in/code', ['code' => $old])
        ->assertSessionHasErrors(['code' => 'This code has expired. Tap "Send a new code" to get another one.']);

    $this->post('/patient/sign-in/code/resend')->assertSessionHasNoErrors()->assertRedirect('/patient/sign-in/code');
    $new = $this->codeFor(NEW_MOBILE);
    if ($new !== $old) {
        $this->post('/patient/sign-in/code', ['code' => $old])->assertSessionHasErrors('code');
    }
    $this->post('/patient/sign-in/code', ['code' => $new])->assertSessionHasNoErrors()->assertRedirect('/patient/sign-up');
});

it('makes the patient wait between codes and limits codes per hour', function () {
    $this->post('/patient/sign-in', ['mobile' => NEW_MOBILE]);
    $this->post('/patient/sign-in/code/resend')->assertSessionHasErrors(['code' => 'Please wait 60 seconds before asking for another code.']);
    expect(PatientLoginCode::query()->count())->toBe(1);

    for ($i = 2; $i <= 5; $i++) {
        $this->travel(61)->seconds();
        $this->post('/patient/sign-in/code/resend')->assertSessionHasNoErrors();
    }
    $this->travel(61)->seconds();
    $this->post('/patient/sign-in/code/resend')->assertSessionHasErrors('code');
    expect(PatientLoginCode::query()->count())->toBe(5)
        ->and(count($this->fakeSms()->messages()))->toBe(5);
});

it('refuses a code check or sign-up without a verified mobile in the session', function () {
    $this->get('/patient/sign-in/code')->assertRedirect('/patient/sign-in');
    $this->post('/patient/sign-in/code', ['code' => '123456'])->assertRedirect('/patient/sign-in');
    $this->get('/patient/sign-up')->assertRedirect('/patient/sign-in');
    $this->post('/patient/sign-up', ['name' => 'Asha Verma', 'dob' => '1990-05-10', 'gender' => 'female', 'own_details' => '1'])
        ->assertRedirect('/patient/sign-in');
    expect(PatientAccount::query()->count())->toBe(0);
});

it('validates the mobile number and the sign-up details in plain words', function () {
    $this->post('/patient/sign-in', ['mobile' => '12345'])
        ->assertSessionHasErrors(['mobile' => 'Enter a 10-digit Indian mobile number (it starts with 6, 7, 8 or 9).']);

    $this->verifyMobile(NEW_MOBILE);
    $this->post('/patient/sign-up', ['name' => 'Ravi Kumar', 'dob' => now()->subYears(12)->format('Y-m-d'), 'gender' => 'male'])
        ->assertSessionHasErrors([
            'dob' => 'Online sign-up is for adults (18 or older). Please register a child at Reception.',
            'own_details' => 'Please confirm these are your own details.',
        ]);
    $this->post('/patient/sign-up', ['name' => '', 'dob' => '', 'gender' => '', 'own_details' => '1'])
        ->assertSessionHasErrors(['name', 'dob', 'gender']);
    expect(PatientAccount::query()->count())->toBe(0);
});

it('says online sign-in is unavailable when no SMS provider is configured', function () {
    config(['hms.sms.driver' => 'disabled']);
    app()->forgetInstance(SmsSender::class);

    $this->get('/patient/sign-in')->assertInertia(fn (Assert $page) => $page->where('sms_available', false));
    $this->post('/patient/sign-in', ['mobile' => NEW_MOBILE])
        ->assertSessionHasErrors(['mobile' => 'Online sign-in is not available right now. Please call or visit Reception to book.']);
});

it('never offers the fake SMS driver or the test inbox in production', function () {
    app()->detectEnvironment(fn () => 'production');
    app()->forgetInstance(SmsSender::class);

    expect(app(SmsSender::class))->toBeInstanceOf(DisabledSmsSender::class)
        ->and(PatientPortalServiceProvider::showsFakeOutbox())->toBeFalse();
});

it('shows the local test SMS inbox only in local and testing', function () {
    $this->post('/patient/sign-in', ['mobile' => NEW_MOBILE]);

    $this->get('/dev/sms')->assertOk()->assertSee('98XXXX0142')->assertSee($this->codeFor(NEW_MOBILE))->assertDontSee(NEW_MOBILE);
});
