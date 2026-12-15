<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

it('has no self-registration', function () {
    expect(Route::has('register'))->toBeFalse();

    $this->get('/register')->assertNotFound();
    $this->post('/register', [
        'name' => 'Someone', 'email' => 'someone@example.test',
        'password' => 'password', 'password_confirmation' => 'password',
    ])->assertNotFound();

    expect(User::query()->count())->toBe(0);
    $this->assertGuest();
});

it('does not link to registration from the login page', function () {
    expect(file_get_contents(resource_path('js/pages/auth/Login.vue')))->not->toContain("route('register')")
        ->and(file_get_contents(resource_path('js/pages/Welcome.vue')))->not->toContain("route('register')");
});

it('logs in by email', function () {
    $user = User::factory()->withRoles('doctor')->inBranch()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect('/dashboards/doctor');

    $this->assertAuthenticatedAs($user);
});

it('refuses login for a deactivated user with the generic error', function () {
    $user = User::factory()->withRoles('doctor')->inactive()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => trans('auth.failed')]);

    $this->assertGuest();
});

it('ends an active session on the next request after deactivation', function () {
    $user = User::factory()->withRoles('receptionist')->inBranch()->create();

    $this->actingAs($user)->get('/dashboards/reception')->assertOk();

    // An admin deactivates the account elsewhere; the next request re-reads the user row.
    User::query()->whereKey($user->id)->update(['is_active' => false]);
    $user->refresh();

    $this->get('/dashboards/reception')
        ->assertRedirect('/login')
        ->assertSessionHas('status', 'Your account is deactivated. Contact an administrator.');
    $this->assertGuest();

    $this->get('/dashboards/reception')->assertRedirect('/login');
});

it('answers 401 to JSON requests from a deactivated session', function () {
    $user = User::factory()->withRoles('receptionist')->inBranch()->create();
    $user->is_active = false;

    $this->actingAs($user)->getJson('/dashboards/reception')->assertUnauthorized();
    $this->assertGuest();
});

it('locks the login after 5 failed attempts, even with the right password', function () {
    $user = User::factory()->create(['email' => 'locked.user@example.test']);

    foreach (range(1, 5) as $_) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors(['email' => trans('auth.failed')]);
    }

    $response = $this->post('/login', ['email' => $user->email, 'password' => 'password']);

    $response->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->toContain('Too many login attempts');
    $this->assertGuest();
});

it('does not lock out after 4 failed attempts', function () {
    $user = User::factory()->create();

    foreach (range(1, 4) as $_) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
    }

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('requires two-factor for doctors, billing and admins only', function (string $role, bool $required) {
    expect(User::factory()->withRoles($role)->create()->requiresTwoFactor())->toBe($required);
})->with([
    ['doctor', true],
    ['billing', true],
    ['admin', true],
    ['receptionist', false],
    ['nurse', false],
    ['lab_technician', false],
    ['pharmacist', false],
]);

it('enforces two-factor login for doctor, billing and admin accounts', function () {
    $doctor = User::factory()->withRoles('doctor')->create();

    $this->post('/login', ['email' => $doctor->email, 'password' => 'password']);

    $this->assertGuest(); // must be challenged for a second factor first
})->skip('TODO: 2FA is out of scope for this phase; enforce User::requiresTwoFactor() at login.');
