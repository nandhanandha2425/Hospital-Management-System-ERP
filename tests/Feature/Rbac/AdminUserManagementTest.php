<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('inertia.testing.page_paths', [resource_path('js/pages')]); // pages live in js/pages (lower case)
    $this->branch = Branch::query()->create(['name' => 'Main Branch', 'code' => 'BR1']);
    $this->otherBranch = Branch::query()->create(['name' => 'Other Branch', 'code' => 'BR2']);
    $this->admin = User::factory()->withRoles('admin')->inBranch($this->branch)->create();
});

function newUserPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Synthetic Nurse',
        'email' => 'synthetic.nurse@example.test',
        'staff_id' => 'N-001',
        'roles' => ['nurse'],
        'branches' => [test()->branch->id],
    ], $overrides);
}

it('forbids every user-management endpoint to non-admins', function (string $role) {
    $actor = User::factory()->withRoles($role)->inBranch($this->branch)->create();
    $target = User::factory()->withRoles('nurse')->inBranch($this->branch)->create();

    $this->actingAs($actor)->get('/admin/users')->assertForbidden();
    $this->actingAs($actor)->get('/admin/users/create')->assertForbidden();
    $this->actingAs($actor)->post('/admin/users', newUserPayload())->assertForbidden();
    $this->actingAs($actor)->get("/admin/users/{$target->id}/edit")->assertForbidden();
    $this->actingAs($actor)->put("/admin/users/{$target->id}", newUserPayload(['roles' => ['admin']]))->assertForbidden();
    $this->actingAs($actor)->post("/admin/users/{$target->id}/deactivate")->assertForbidden();

    expect(User::query()->where('email', 'synthetic.nurse@example.test')->exists())->toBeFalse()
        ->and($target->fresh()->isActive())->toBeTrue()
        ->and($target->fresh()->roleNames())->toBe(['nurse']);
})->with(['receptionist', 'doctor', 'nurse', 'lab_technician', 'pharmacist', 'billing']);

it('lists users of the admin\'s branches only', function () {
    User::factory()->withRoles('nurse')->inBranch($this->branch)->create(['name' => 'Visible Nurse']);
    User::factory()->withRoles('nurse')->inBranch($this->otherBranch)->create(['name' => 'Hidden Nurse']);

    $response = $this->actingAs($this->admin)->get('/admin/users')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/users/Index')->has('users.data', 2));

    $names = collect($response->viewData('page')['props']['users']['data'])->pluck('name');
    expect($names)->toContain('Visible Nurse')->not->toContain('Hidden Nurse');
});

it('creates a user with a one-time generated password and audits it', function () {
    Log::spy();

    $response = $this->actingAs($this->admin)->post('/admin/users', newUserPayload());

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/users/Created')
        ->where('user.email', 'synthetic.nurse@example.test')
        ->has('password'));

    $password = $response->viewData('page')['props']['password'];
    $user = User::query()->where('email', 'synthetic.nurse@example.test')->sole();

    expect(strlen($password))->toBeGreaterThanOrEqual(16)
        ->and(Hash::check($password, $user->password))->toBeTrue()
        ->and($user->isActive())->toBeTrue()
        ->and($user->staff_id)->toBe('N-001')
        ->and($user->roleNames())->toBe(['nurse'])
        ->and($user->branchIds())->toBe([$this->branch->id])
        ->and(session()->all())->not->toContain($password);

    $log = AuditLog::query()->where('action', 'user.created')->sole();
    expect($log->user_id)->toBe($this->admin->id)
        ->and($log->entity_id)->toBe((string) $user->id)
        ->and($log->branch_id)->toBe($this->branch->id)
        ->and($log->metadata)->toBe(['branch_ids' => [$this->branch->id], 'roles' => ['nurse']]);

    expect(json_encode(DB::table('audit_logs')->get()))->not->toContain($password)
        ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain('synthetic.nurse');

    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('debug');

    // The new account can log in with the generated password.
    auth()->logout();
    $this->post('/login', ['email' => 'synthetic.nurse@example.test', 'password' => $password])->assertRedirect('/dashboards/nurse');
});

it('validates roles, bundles and branches on create', function (array $overrides, string $errorKey) {
    User::factory()->create(['email' => 'dup@example.test']);
    $this->actingAs($this->admin)->post('/admin/users', newUserPayload($overrides))->assertSessionHasErrors($errorKey);

    expect(User::query()->where('email', 'synthetic.nurse@example.test')->exists())->toBeFalse();
})->with([
    'unknown role' => [['roles' => ['super_admin']], 'roles.0'],
    'no roles' => [['roles' => []], 'roles'],
    'bundle without base role' => [['roles' => ['senior_lab_technician']], 'roles'],
    'bundle on wrong role' => [['roles' => ['nurse', 'senior_lab_technician']], 'roles'],
    'no branch' => [['branches' => []], 'branches'],
    'branch the admin is not in' => [['branches' => [999]], 'branches.0'],
    'duplicate email' => [['email' => 'dup@example.test'], 'email'],
]);

it('refuses to grant a branch the admin does not belong to', function () {
    $this->actingAs($this->admin)
        ->post('/admin/users', newUserPayload(['branches' => [$this->otherBranch->id]]))
        ->assertSessionHasErrors('branches.0');
});

it('assigns a bundle together with its base role', function () {
    $this->actingAs($this->admin)
        ->post('/admin/users', newUserPayload(['roles' => ['lab_technician', 'senior_lab_technician']]))
        ->assertOk();

    $user = User::query()->where('email', 'synthetic.nurse@example.test')->sole();
    expect($user->hasPermission('lab.results.approve'))->toBeTrue();
});

it('changes roles and audits user.role_changed', function () {
    $target = User::factory()->withRoles('nurse')->inBranch($this->branch)->create();

    $this->actingAs($this->admin)->put("/admin/users/{$target->id}", [
        'name' => $target->name,
        'email' => $target->email,
        'roles' => ['nurse', 'receptionist'],
        'branches' => [$this->branch->id],
    ])->assertRedirect('/admin/users');

    expect($target->fresh()->roleNames())->toEqualCanonicalizing(['nurse', 'receptionist']);

    $log = AuditLog::query()->where('action', 'user.role_changed')->sole();
    expect($log->entity_id)->toBe((string) $target->id)
        ->and($log->metadata)->toBe(['added' => ['receptionist'], 'removed' => []]);

    expect(AuditLog::query()->where('action', 'user.updated')->exists())->toBeFalse();
});

it('keeps memberships in branches the admin does not manage', function () {
    $target = User::factory()->withRoles('nurse')->inBranch($this->branch, $this->otherBranch)->create();

    $this->actingAs($this->admin)->put("/admin/users/{$target->id}", [
        'name' => 'Renamed', 'email' => $target->email, 'roles' => ['nurse'], 'branches' => [$this->branch->id],
    ])->assertRedirect();

    expect($target->fresh()->branches()->pluck('branches.id')->sort()->values()->all())
        ->toBe([$this->branch->id, $this->otherBranch->id]);

    expect(AuditLog::query()->where('action', 'user.updated')->sole()->metadata)->toBe(['fields' => ['name']]);
});

it('returns 404 for users outside the admin\'s branches', function () {
    $stranger = User::factory()->withRoles('nurse')->inBranch($this->otherBranch)->create();

    $this->actingAs($this->admin)->get("/admin/users/{$stranger->id}/edit")->assertNotFound();
    $this->actingAs($this->admin)->post("/admin/users/{$stranger->id}/deactivate")->assertNotFound();

    expect($stranger->fresh()->isActive())->toBeTrue();
});

it('deactivates a user, audits it and ends their session', function () {
    $target = User::factory()->withRoles('receptionist')->inBranch($this->branch)->create();

    $this->actingAs($this->admin)->post("/admin/users/{$target->id}/deactivate")->assertRedirect('/admin/users');

    expect($target->fresh()->isActive())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'user.deactivated')->sole()->entity_id)->toBe((string) $target->id);

    // The deactivated user's next request is refused.
    $this->app['auth']->forgetGuards();
    $this->actingAs($target->fresh())->get('/dashboards/reception')
        ->assertRedirect('/login')
        ->assertSessionHas('status', 'Your account is deactivated. Contact an administrator.');
    $this->assertGuest();
});

it('deletes the deactivated user\'s database sessions', function () {
    config()->set('session.driver', 'database');
    $target = User::factory()->withRoles('receptionist')->inBranch($this->branch)->create();
    DB::table('sessions')->insert(['id' => 'synthetic-session', 'user_id' => $target->id, 'payload' => '', 'last_activity' => time()]);

    $this->actingAs($this->admin)->post("/admin/users/{$target->id}/deactivate");

    expect(DB::table('sessions')->where('user_id', $target->id)->exists())->toBeFalse();
});

it('does not let an admin deactivate themselves or drop their own admin role', function () {
    $this->actingAs($this->admin)->post("/admin/users/{$this->admin->id}/deactivate")->assertSessionHasErrors('user');
    $this->actingAs($this->admin)->put("/admin/users/{$this->admin->id}", [
        'name' => $this->admin->name, 'email' => $this->admin->email, 'roles' => ['receptionist'], 'branches' => [$this->branch->id],
    ])->assertSessionHasErrors('roles');

    expect($this->admin->fresh()->isActive())->toBeTrue()
        ->and($this->admin->fresh()->roleNames())->toBe(['admin']);
});

it('reactivates a user and audits it', function () {
    $target = User::factory()->withRoles('nurse')->inBranch($this->branch)->inactive()->create();

    $this->actingAs($this->admin)->post("/admin/users/{$target->id}/reactivate")->assertRedirect();

    expect($target->fresh()->isActive())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'user.reactivated')->exists())->toBeTrue();
});

it('renders the create and edit forms', function () {
    $target = User::factory()->withRoles('nurse')->inBranch($this->branch)->create();

    $this->actingAs($this->admin)->get('/admin/users/create')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/users/Create')->has('roles', 7)->has('bundles', 2)->has('branches', 1));

    $this->actingAs($this->admin)->get("/admin/users/{$target->id}/edit")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/users/Edit')->where('user.id', $target->id));
});
