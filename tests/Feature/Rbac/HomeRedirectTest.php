<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// The starter kit keeps pages in resources/js/pages (lower case).
beforeEach(fn () => config()->set('inertia.testing.page_paths', [resource_path('js/pages')]));

it('sends each role to its home after login', function (array $roles, string $path) {
    $user = User::factory()->withRoles(...$roles)->inBranch()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect($path);
})->with([
    'receptionist' => [['receptionist'], '/dashboards/reception'],
    'doctor' => [['doctor'], '/dashboards/doctor'],
    'nurse' => [['nurse'], '/dashboards/nurse'],
    'admin' => [['admin'], '/dashboards/admin'],
    'lab technician (later phase)' => [['lab_technician'], '/dashboard'],
    'senior lab technician (bundle is not a role)' => [['lab_technician', 'senior_lab_technician'], '/dashboard'],
    'pharmacist (later phase)' => [['pharmacist'], '/dashboard'],
    'billing (later phase)' => [['billing'], '/dashboard'],
    'no role' => [[], '/dashboard'],
    'several roles' => [['doctor', 'admin'], '/home/roles'],
]);

it('redirects /home to the role home', function () {
    $nurse = User::factory()->withRoles('nurse')->inBranch()->create();

    $this->actingAs($nurse)->get('/home')->assertRedirect('/dashboards/nurse');
});

it('offers multi-role users a role switcher with only their roles', function () {
    $user = User::factory()->withRoles('receptionist', 'nurse')->inBranch()->create();

    $this->actingAs($user)->get('/home/roles')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboards/RoleSwitcher')
            ->has('roles', 2)
            ->where('roles.0.name', 'receptionist')
            ->where('roles.0.href', '/dashboards/reception')
            ->where('roles.1.name', 'nurse')
            ->where('roles.1.href', '/dashboards/nurse'));

    $this->actingAs($user)->get('/dashboards/reception')->assertOk()->assertInertia(fn (Assert $page) => $page->component('dashboards/Reception'));
    $this->actingAs($user)->get('/dashboards/nurse')->assertOk();
    $this->actingAs($user)->get('/dashboards/doctor')->assertForbidden();
});

it('shares effective permissions with the UI', function () {
    $user = User::factory()->withRoles('lab_technician')->inBranch()->create();

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('auth.roles', ['lab_technician'])
        ->where('auth.permissions', ['patients.view', 'lab.orders.view', 'lab.samples.collect', 'lab.samples.receive', 'lab.results.view', 'lab.results.enter']));
});
