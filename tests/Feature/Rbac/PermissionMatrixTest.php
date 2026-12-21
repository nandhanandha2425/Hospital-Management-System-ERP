<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\PermissionRegistry;
use App\Services\Rbac\PermissionSynchronizer;
use Illuminate\Support\Facades\Gate;

/*
| The exact role -> permission matrix. This list is deliberately written out
| by hand: any change to config/permissions.php must be mirrored here, so a
| permission can never land in another role's column by accident.
*/
const EXPECTED_PERMISSIONS = [
    'patients.view', 'patients.create', 'patients.edit', 'patients.merge', 'patients.portal.verify',
    'appointments.view', 'appointments.create', 'appointments.edit', 'appointments.cancel', 'appointments.checkin',
    'queue.view', 'queue.manage',
    'vitals.view', 'vitals.create', 'vitals.edit',
    'consultations.view', 'consultations.create', 'consultations.edit', 'consultations.sign',
    'prescriptions.view', 'prescriptions.create', 'prescriptions.edit', 'prescriptions.cancel', 'prescriptions.dispense',
    'lab.orders.view', 'lab.orders.create', 'lab.orders.cancel',
    'lab.samples.collect', 'lab.samples.receive',
    'lab.results.view', 'lab.results.enter', 'lab.results.approve', 'lab.results.release', 'lab.results.coverage.manage',
    'pharmacy.stock.view', 'pharmacy.stock.manage', 'pharmacy.stock.adjust',
    'billing.invoices.view', 'billing.invoices.create', 'billing.invoices.edit',
    'billing.payments.create', 'billing.refunds.request', 'billing.refunds.approve', 'billing.prices.manage',
    'ipd.view', 'ipd.admit', 'ipd.beds.manage', 'ipd.transfer', 'ipd.discharge',
    'users.manage', 'audit.view', 'reports.view', 'reports.payments.view',
];

const EXPECTED_MATRIX = [
    'receptionist' => [
        'patients.view', 'patients.create', 'patients.edit', 'patients.portal.verify',
        'appointments.view', 'appointments.create', 'appointments.edit', 'appointments.cancel', 'appointments.checkin',
        'queue.view', 'queue.manage',
        'vitals.view', 'vitals.create', 'vitals.edit',
        'ipd.view', 'ipd.admit',
    ],
    'doctor' => [
        'patients.view', 'appointments.view', 'queue.view', 'vitals.view',
        'consultations.view', 'consultations.create', 'consultations.edit', 'consultations.sign',
        'prescriptions.view', 'prescriptions.create', 'prescriptions.edit', 'prescriptions.cancel',
        'lab.orders.view', 'lab.orders.create', 'lab.orders.cancel',
        'lab.results.view', 'lab.results.release',
        'ipd.view', 'ipd.admit', 'ipd.discharge',
    ],
    'nurse' => [
        'patients.view', 'appointments.view', 'queue.view',
        'vitals.view', 'vitals.create', 'vitals.edit',
        'consultations.view',
        'lab.orders.view', 'lab.samples.collect',
        'ipd.view', 'ipd.beds.manage', 'ipd.transfer',
    ],
    'lab_technician' => [
        'patients.view', 'lab.orders.view', 'lab.samples.collect', 'lab.samples.receive', 'lab.results.view', 'lab.results.enter',
    ],
    'pharmacist' => [
        'patients.view', 'prescriptions.view', 'prescriptions.dispense', 'pharmacy.stock.view', 'pharmacy.stock.manage',
    ],
    'billing' => [
        'patients.view', 'appointments.view',
        'billing.invoices.view', 'billing.invoices.create', 'billing.invoices.edit',
        'billing.payments.create', 'billing.refunds.request', 'reports.payments.view',
    ],
    'admin' => [
        'users.manage', 'lab.results.coverage.manage', 'audit.view', 'reports.view', 'reports.payments.view', 'billing.refunds.approve', 'billing.prices.manage',
        'patients.view', 'patients.merge', 'ipd.view',
    ],
];

const EXPECTED_BUNDLES = [
    'senior_lab_technician' => ['requires' => 'lab_technician', 'permissions' => ['lab.results.approve']],
    'head_pharmacist' => ['requires' => 'pharmacist', 'permissions' => ['pharmacy.stock.adjust']],
];

function sortedList(array $values): array
{
    $values = array_values($values);
    sort($values);

    return $values;
}

it('defines exactly the expected permissions', function () {
    expect(sortedList(app(PermissionRegistry::class)->permissions()))->toBe(sortedList(EXPECTED_PERMISSIONS));
});

it('defines exactly the seven login roles', function () {
    expect(app(PermissionRegistry::class)->roleNames())
        ->toBe(['receptionist', 'doctor', 'nurse', 'lab_technician', 'pharmacist', 'billing', 'admin']);
});

it('grants each role exactly its column of the matrix', function (string $role) {
    expect(sortedList(app(PermissionRegistry::class)->permissionsForRole($role)))
        ->toBe(sortedList(EXPECTED_MATRIX[$role]));
})->with(array_keys(EXPECTED_MATRIX));

it('defines exactly the expected bundles', function () {
    $registry = app(PermissionRegistry::class);

    expect($registry->bundleNames())->toBe(array_keys(EXPECTED_BUNDLES));

    foreach (EXPECTED_BUNDLES as $bundle => $definition) {
        expect($registry->requiredRole($bundle))->toBe($definition['requires'])
            ->and(sortedList($registry->permissionsForRole($bundle)))->toBe(sortedList($definition['permissions']));
    }
});

it('enforces the matrix through Gates for every role and every permission', function (string $role) {
    $user = User::factory()->withRoles($role)->create();

    foreach (EXPECTED_PERMISSIONS as $permission) {
        expect(Gate::forUser($user)->allows($permission))
            ->toBe(in_array($permission, EXPECTED_MATRIX[$role], true), "{$role} / {$permission}");
    }
})->with(array_keys(EXPECTED_MATRIX));

it('keeps clinical authoring away from admin', function () {
    $admin = User::factory()->withRoles('admin')->create();

    foreach (['consultations.view', 'consultations.create', 'consultations.edit', 'consultations.sign', 'vitals.edit', 'vitals.create'] as $permission) {
        expect($admin->hasPermission($permission))->toBeFalse($permission);
    }
});

it('limits lab result approval and stock adjustment to their bundles', function () {
    $holders = collect(app(PermissionRegistry::class)->roleNames())
        ->filter(fn ($role) => array_intersect(['lab.results.approve', 'pharmacy.stock.adjust'], app(PermissionRegistry::class)->permissionsForRole($role)) !== []);

    expect($holders->all())->toBe([]);
});

it('adds bundle permissions on top of the base role', function () {
    $senior = User::factory()->withRoles('lab_technician', 'senior_lab_technician')->create();
    $head = User::factory()->withRoles('pharmacist', 'head_pharmacist')->create();

    expect(sortedList($senior->permissionNames()))->toBe(sortedList([...EXPECTED_MATRIX['lab_technician'], 'lab.results.approve']))
        ->and(sortedList($head->permissionNames()))->toBe(sortedList([...EXPECTED_MATRIX['pharmacist'], 'pharmacy.stock.adjust']));
});

it('grants nothing for a bundle held without its base role', function () {
    $user = User::factory()->withRoles('senior_lab_technician')->create();

    expect($user->permissionNames())->toBe([])
        ->and(Gate::forUser($user)->allows('lab.results.approve'))->toBeFalse();
});

it('unions permissions across several roles', function () {
    $user = User::factory()->withRoles('receptionist', 'billing')->create();

    expect(sortedList($user->permissionNames()))
        ->toBe(sortedList(array_unique([...EXPECTED_MATRIX['receptionist'], ...EXPECTED_MATRIX['billing']])));
});

it('gives a deactivated user no permissions at all', function () {
    $user = User::factory()->withRoles('admin')->inactive()->create();

    expect($user->permissionNames())->toBe([])
        ->and(Gate::forUser($user)->allows('users.manage'))->toBeFalse();
});

it('grants nothing for a role name the config does not know', function () {
    $user = User::factory()->create();
    $role = Role::query()->create(['name' => 'super_admin', 'label' => 'Rogue', 'type' => Role::TYPE_ROLE]);
    $user->roles()->attach($role);

    expect($user->fresh()->permissionNames())->toBe([]);
});

it('denies unknown abilities', function () {
    $user = User::factory()->withRoles('admin')->create();

    expect(Gate::forUser($user)->allows('patients.delete'))->toBeFalse();
});

it('mirrors the config into the database on sync, idempotently', function () {
    $synchronizer = app(PermissionSynchronizer::class);
    $synchronizer->sync();
    $synchronizer->sync();

    expect(Permission::query()->count())->toBe(count(EXPECTED_PERMISSIONS))
        ->and(Role::query()->loginRoles()->count())->toBe(7)
        ->and(Role::query()->bundles()->pluck('requires', 'name')->all())
        ->toEqual(['senior_lab_technician' => 'lab_technician', 'head_pharmacist' => 'pharmacist']);

    foreach ([...EXPECTED_MATRIX, ...array_map(fn ($b) => $b['permissions'], EXPECTED_BUNDLES)] as $role => $permissions) {
        $stored = Role::query()->where('name', $role)->sole()->permissions()->pluck('name')->all();
        expect(sortedList($stored))->toBe(sortedList($permissions), $role);
    }

    expect($synchronizer->drift())->toBe([]);
});

it('removes permissions and roles that were dropped from the config', function () {
    app(PermissionSynchronizer::class)->sync();
    $user = User::factory()->withRoles('nurse')->create();

    config()->set('permissions.roles.nurse', null);
    config()->set('permissions.roles', array_filter(config('permissions.roles')));
    $result = app(PermissionSynchronizer::class)->sync();

    expect($result['removed_roles'])->toBe(['nurse'])
        ->and(Role::query()->where('name', 'nurse')->exists())->toBeFalse()
        ->and($user->fresh()->roleNames())->toBe([]);
});

it('reports drift with permissions:sync --check', function () {
    $this->artisan('permissions:sync', ['--check' => true])->assertFailed();
    $this->artisan('permissions:sync')->assertSuccessful();
    $this->artisan('permissions:sync', ['--check' => true])->assertSuccessful();

    Permission::query()->where('name', 'users.manage')->delete();
    $this->artisan('permissions:sync', ['--check' => true])->assertFailed();
});

it('rejects a config that grants an unknown permission', function () {
    config()->set('permissions.roles.doctor.permissions', ['patients.view', 'patients.delete']);

    $this->artisan('permissions:sync')->assertFailed();
    expect(Role::query()->count())->toBe(0);
});
