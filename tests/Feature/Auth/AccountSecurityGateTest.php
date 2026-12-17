<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;

/** Helpers --------------------------------------------------------------------------------- */
function g2fa(): Google2FA
{
    return app(Google2FA::class);
}

/** A code for the current step plus an offset (offsets stay inside the +/-1 window). */
function totp(string $secret, int $stepOffset = 0): string
{
    return g2fa()->oathTotp($secret, g2fa()->getTimestamp() + $stepOffset);
}

function enrol(User $user, $test): array
{
    $test->actingAs($user)->get('/two-factor/setup')->assertOk();
    $secret = $user->fresh()->two_factor_secret;

    $page = $test->actingAs($user)->post('/two-factor/confirm', ['code' => totp($secret)]);
    $page->assertOk();

    return [$secret, $user->fresh()];
}

/** First-login password change ------------------------------------------------------------- */
describe('first-login password change', function () {
    it('locks every page except password change and logout while the password is temporary', function () {
        $user = User::factory()->withRoles('receptionist')->inBranch()->create(['must_change_password' => true]);

        $this->actingAs($user)->get('/home')->assertRedirect(route('password.edit'));
        $this->actingAs($user)->get('/patients/search')->assertRedirect(route('password.edit'));
        $this->actingAs($user)->get('/settings/password')->assertOk();
        $this->actingAs($user)->post('/logout')->assertRedirect();
    });

    it('blocks JSON endpoints with 403 instead of a redirect', function () {
        $user = User::factory()->withRoles('receptionist')->inBranch()->create(['must_change_password' => true]);

        $this->actingAs($user)->getJson('/opd/queue.json')->assertForbidden();
    });

    it('unlocks after the user sets their own password, and audits it', function () {
        $user = User::factory()->withRoles('receptionist')->inBranch()->create(['must_change_password' => true]);

        $this->actingAs($user)->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'A-new-Strong-Pass-9',
            'password_confirmation' => 'A-new-Strong-Pass-9',
        ])->assertRedirect(route('home.redirect'));

        $user->refresh();
        expect($user->must_change_password)->toBeFalse()
            ->and($user->password_changed_at)->not->toBeNull()
            ->and(password_verify('A-new-Strong-Pass-9', $user->password))->toBeTrue();

        $this->actingAs($user)->get('/home')->assertRedirect('/dashboards/reception');

        $log = AuditLog::query()->where('action', 'user.password_changed')->latest('id')->first();
        expect($log)->not->toBeNull()
            ->and($log->user_id)->toBe($user->id)
            ->and($log->metadata['first_login'])->toBeTrue();
    });

    it('rejects reusing the temporary password and keeps the lock', function () {
        $user = User::factory()->withRoles('receptionist')->inBranch()->create(['must_change_password' => true]);

        $this->actingAs($user)->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('password');

        expect($user->fresh()->must_change_password)->toBeTrue();
    });

    it('is set on accounts created by an administrator', function () {
        $admin = User::factory()->withRoles('admin')->inBranch()->create();
        $branch = $admin->branches()->first();

        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'New Nurse', 'email' => 'new.nurse@example.test', 'staff_id' => 'N-1',
            'roles' => ['nurse'], 'branches' => [$branch->id],
        ])->assertOk();

        expect(User::query()->where('email', 'new.nurse@example.test')->value('must_change_password'))->toBeTrue();
    });

    it('does not lock ordinary accounts', function () {
        $user = User::factory()->withRoles('receptionist')->inBranch()->create();

        $this->actingAs($user)->get('/home')->assertRedirect('/dashboards/reception');
    });
});

/** Two-factor ------------------------------------------------------------------------------ */
describe('two-factor authentication', function () {
    beforeEach(function () {
        config(['hms.enforce_two_factor' => true]);
        RateLimiter::clear('two-factor:*');
    });

    it('sends doctor, billing and admin accounts to enrolment first', function (string $role) {
        $user = User::factory()->withRoles($role)->inBranch()->create();

        $this->actingAs($user)->get('/home')->assertRedirect(route('two-factor.setup'));
        $this->actingAs($user)->getJson('/opd/queue.json')->assertForbidden();
    })->with(['doctor', 'billing', 'admin']);

    it('does not gate receptionist, nurse, lab or pharmacy accounts', function (string $role) {
        $user = User::factory()->withRoles($role)->inBranch()->create();

        $location = $this->actingAs($user)->get('/home')->assertRedirect()->headers->get('Location');

        expect($location)->not->toContain('two-factor')->not->toContain('settings/password');
    })->with(['receptionist', 'nurse', 'lab_technician', 'pharmacist']);

    it('shows a QR code and the key on the setup page, and the secret is encrypted at rest', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();

        $this->actingAs($user)->get('/two-factor/setup')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('auth/TwoFactorSetup')
                ->where('qrSvg', fn ($svg) => str_contains($svg, '<svg'))
                ->has('secret'));

        $secret = $user->fresh()->two_factor_secret;
        $raw = DB::table('users')->where('id', $user->id)->value('two_factor_secret');

        expect($secret)->toHaveLength(32)
            ->and($raw)->not->toBe($secret)
            ->and($raw)->not->toContain($secret)
            ->and($user->fresh()->toArray())->not->toHaveKey('two_factor_secret');
    });

    it('does not 405 when the recovery-codes page is refreshed', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();
        [, $user] = enrol($user, $this);

        $this->actingAs($user)->get('/two-factor/confirm')->assertRedirect(route('home.redirect'));
    });

    it('keeps the same pending secret when the setup page is reloaded', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();

        $this->actingAs($user)->get('/two-factor/setup');
        $first = $user->fresh()->two_factor_secret;
        $this->actingAs($user)->get('/two-factor/setup');

        expect($user->fresh()->two_factor_secret)->toBe($first);
    });

    it('rejects a wrong enrolment code and audits the failure', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();
        $this->actingAs($user)->get('/two-factor/setup');

        $this->actingAs($user)->post('/two-factor/confirm', ['code' => '000000'])->assertSessionHasErrors('code');

        expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse()
            ->and(AuditLog::query()->where('action', 'auth.two_factor_enrol_failed')->count())->toBe(1);
    });

    it('confirms enrolment, shows 8 recovery codes once, stores them hashed and lets the user in', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();
        $this->actingAs($user)->get('/two-factor/setup');
        $secret = $user->fresh()->two_factor_secret;

        $response = $this->actingAs($user)->post('/two-factor/confirm', ['code' => totp($secret)]);

        $response->assertOk()->assertInertia(fn ($page) => $page->component('auth/TwoFactorRecoveryCodes')->has('codes', 8));

        $plain = $response->viewData('page')['props']['codes'];
        $user->refresh();

        expect($user->hasTwoFactorEnabled())->toBeTrue()
            ->and($user->two_factor_recovery_codes)->toHaveCount(8)
            ->and($user->two_factor_recovery_codes)->not->toContain($plain[0])
            ->and(password_verify($plain[0], $user->two_factor_recovery_codes[0]))->toBeTrue();

        $this->actingAs($user)->get('/home')->assertRedirect('/dashboards/doctor');
        expect(AuditLog::query()->where('action', 'auth.two_factor_enabled')->count())->toBe(1);
    });

    it('challenges an enrolled user on a new session and accepts a valid code', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();
        [$secret, $user] = enrol($user, $this);

        auth()->logout();
        $this->flushSession();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->get('/home')->assertRedirect(route('two-factor.challenge'));
        $this->get('/dashboards/doctor')->assertRedirect(route('two-factor.challenge'));
        $this->get('/two-factor/challenge')->assertOk()->assertInertia(fn ($p) => $p->component('auth/TwoFactorChallenge'));

        // A different 30-second step than the one used at enrolment, so replay protection allows it.
        $this->post('/two-factor/challenge', ['code' => totp($secret, 1)])->assertRedirect();

        $this->get('/dashboards/doctor')->assertOk();
        expect(AuditLog::query()->where('action', 'auth.two_factor_passed')->count())->toBe(1);
    });

    it('rejects a wrong code, audits it and keeps the user gated', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();
        [, $user] = enrol($user, $this);
        $this->flushSession();
        $this->actingAs($user);

        $this->post('/two-factor/challenge', ['code' => '123456'])->assertSessionHasErrors('code');

        $this->get('/dashboards/doctor')->assertRedirect(route('two-factor.challenge'));
        expect(AuditLog::query()->where('action', 'auth.two_factor_failed')->count())->toBe(1);
    });

    it('accepts a code only once (replay protection)', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();
        [$secret, $user] = enrol($user, $this);
        $this->flushSession();
        $this->actingAs($user);

        $code = totp($secret, 1);
        $this->post('/two-factor/challenge', ['code' => $code])->assertSessionHasNoErrors();

        $this->flushSession();
        $this->actingAs($user->fresh());
        $this->post('/two-factor/challenge', ['code' => $code])->assertSessionHasErrors('code');
    });

    it('accepts a recovery code once and audits how many are left', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();
        $this->actingAs($user)->get('/two-factor/setup');
        $secret = $user->fresh()->two_factor_secret;
        $plain = $this->actingAs($user)->post('/two-factor/confirm', ['code' => totp($secret)])->viewData('page')['props']['codes'];
        $this->flushSession();
        $this->actingAs($user->fresh());

        $this->post('/two-factor/challenge', ['recovery_code' => strtoupper($plain[0])])->assertSessionHasNoErrors();
        expect($user->fresh()->two_factor_recovery_codes)->toHaveCount(7);

        $this->flushSession();
        $this->actingAs($user->fresh());
        $this->post('/two-factor/challenge', ['recovery_code' => $plain[0]])->assertSessionHasErrors('recovery_code');

        $log = AuditLog::query()->where('action', 'auth.recovery_code_used')->first();
        expect($log->metadata['recovery_codes_left'])->toBe(7);
    });

    it('locks the challenge after five wrong attempts, even for a correct code', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();
        [$secret, $user] = enrol($user, $this);
        $this->flushSession();
        $this->actingAs($user);

        foreach (range(1, 5) as $_) {
            $this->post('/two-factor/challenge', ['code' => '000000']);
        }

        $this->post('/two-factor/challenge', ['code' => totp($secret, 1)])->assertSessionHasErrors('code');
        $this->get('/dashboards/doctor')->assertRedirect(route('two-factor.challenge'));
        expect(AuditLog::query()->where('action', 'auth.two_factor_locked')->count())->toBeGreaterThanOrEqual(1);
    });

    it('never writes the secret, codes or recovery codes to the audit log', function () {
        $user = User::factory()->withRoles('doctor')->inBranch()->create();
        $this->actingAs($user)->get('/two-factor/setup');
        $secret = $user->fresh()->two_factor_secret;
        $code = totp($secret);
        $plain = $this->actingAs($user)->post('/two-factor/confirm', ['code' => $code])->viewData('page')['props']['codes'];

        $dump = AuditLog::query()->get()->toJson();

        expect($dump)->not->toContain($secret)->not->toContain($code)->not->toContain($plain[0]);
    });

    it('lets an administrator reset a lost device with a reason, forcing re-enrolment', function () {
        $admin = User::factory()->withRoles('admin')->inBranch()->create();
        $doctor = User::factory()->withRoles('doctor')->inBranch()->create();
        enrol($doctor, $this);
        enrol($admin, $this); // last, so this session belongs to the admin

        $this->actingAs($admin->fresh())->post("/admin/users/{$doctor->id}/two-factor/reset", ['reason' => 'Phone lost, verified in person'])
            ->assertSessionHasNoErrors();

        expect($doctor->fresh()->hasTwoFactorEnabled())->toBeFalse()
            ->and($doctor->fresh()->two_factor_secret)->toBeNull();

        $log = AuditLog::query()->where('action', 'user.two_factor_reset')->first();
        expect($log->reason)->toBe('Phone lost, verified in person')->and($log->user_id)->toBe($admin->id);

        $this->actingAs($doctor->fresh())->get('/home')->assertRedirect(route('two-factor.setup'));
    });

    it('requires a reason and refuses an administrator resetting their own two-factor', function () {
        $admin = User::factory()->withRoles('admin')->inBranch()->create();
        $other = User::factory()->withRoles('doctor')->inBranch()->create();
        [, $admin] = enrol($admin, $this);

        $this->actingAs($admin)->post("/admin/users/{$other->id}/two-factor/reset", [])->assertSessionHasErrors('reason');
        $this->actingAs($admin)->post("/admin/users/{$admin->id}/two-factor/reset", ['reason' => 'testing myself'])->assertSessionHasErrors('reason');
        expect($admin->fresh()->hasTwoFactorEnabled())->toBeTrue();
    });

    it('does not let non-admins reset two-factor', function () {
        $receptionist = User::factory()->withRoles('receptionist')->inBranch()->create();
        $doctor = User::factory()->withRoles('doctor')->inBranch()->create();

        $this->actingAs($receptionist)->post("/admin/users/{$doctor->id}/two-factor/reset", ['reason' => 'because'])->assertForbidden();
    });

    it('is always enforced in production, whatever the setting says', function () {
        config(['hms.enforce_two_factor' => false]);
        $user = User::factory()->withRoles('doctor')->inBranch()->create();

        $this->actingAs($user)->get('/home')->assertRedirect('/dashboards/doctor');

        $this->app['env'] = 'production';
        $this->actingAs($user)->get('/home')->assertRedirect(route('two-factor.setup'));
    });
});
