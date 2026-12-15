<?php

use App\Models\User;
use App\Services\Rbac\PermissionRegistry;
use Illuminate\Support\Facades\Route;

/*
| One representative protected action per role, behind test-only routes
| using the same `can:` middleware real modules use.
*/
const REPRESENTATIVE_ACTIONS = [
    'receptionist' => 'patients.create',
    'doctor' => 'consultations.sign',
    'nurse' => 'ipd.beds.manage',
    'lab_technician' => 'lab.results.enter',
    'pharmacist' => 'prescriptions.dispense',
    'billing' => 'billing.invoices.create',
    'admin' => 'users.manage',
];

beforeEach(function () {
    foreach (REPRESENTATIVE_ACTIONS as $permission) {
        Route::middleware(['web', 'auth', "can:{$permission}"])
            ->post("/_test/rbac/{$permission}", fn () => response('ok'));
    }
});

it('lets the role perform its representative action', function (string $role, string $permission) {
    $user = User::factory()->withRoles($role)->inBranch()->create();

    $this->actingAs($user)->post("/_test/rbac/{$permission}")->assertOk();
})->with(fn () => collect(REPRESENTATIVE_ACTIONS)->map(fn ($p, $r) => [$r, $p])->values()->all());

it('returns 403 to every role that lacks the permission', function (string $permission) {
    $registry = app(PermissionRegistry::class);

    foreach ($registry->roleNames() as $role) {
        $user = User::factory()->withRoles($role)->inBranch()->create();
        $expected = in_array($permission, $registry->permissionsForRole($role), true) ? 200 : 403;

        $this->actingAs($user)->post("/_test/rbac/{$permission}")->assertStatus($expected);
    }
})->with(array_values(REPRESENTATIVE_ACTIONS));

it('returns 403 to a user with no role', function () {
    $this->actingAs(User::factory()->inBranch()->create())->post('/_test/rbac/patients.create')->assertForbidden();
});

it('redirects guests to login', function () {
    $this->post('/_test/rbac/patients.create')->assertRedirect('/login');
});

it('guards role dashboards by role', function () {
    $doctor = User::factory()->withRoles('doctor')->inBranch()->create();

    $this->actingAs($doctor)->get('/dashboards/doctor')->assertOk();
    $this->actingAs($doctor)->get('/dashboards/reception')->assertForbidden();
    $this->actingAs($doctor)->get('/dashboards/admin')->assertForbidden();
});
