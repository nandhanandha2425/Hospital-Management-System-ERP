<?php

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Encounter;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Opd\OpdFixtures;

uses(OpdFixtures::class);

beforeEach(function () {
    config()->set('inertia.testing.page_paths', [resource_path('js/pages')]);
    $this->setUpOpd(); // branch BR1, a doctor and a receptionist, "now" = 2026-12-15 10:00 IST
    $this->withoutVite();
    $this->admin = User::factory()->withRoles('admin')->inBranch($this->branch)->create();
    $this->cardiology = Department::query()->where('name', 'Cardiology')->firstOrFail();
    $this->paediatrics = Department::query()->where('name', 'Paediatrics')->firstOrFail();
});

function doctorPayload(User $doctor, array $overrides = []): array
{
    return array_merge([
        'name' => $doctor->name,
        'email' => $doctor->email,
        'staff_id' => $doctor->staff_id,
        'roles' => ['doctor'],
        'branches' => $doctor->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all(),
    ], $overrides);
}

it('ships a starting list of departments', function () {
    expect(Department::query()->pluck('name')->all())->toContain('General Medicine', 'Paediatrics', 'Orthopaedics', 'Gynaecology');
});

it('offers the department list on the Add and Edit staff forms', function () {
    $this->actingAs($this->admin)->get('/admin/users/create')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/users/Create')->has('departments', Department::count()));

    $this->actingAs($this->admin)->get("/admin/users/{$this->doctor->id}/edit")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/users/Edit')->where('user.department_id', null)->has('departments'));
});

it('creates a doctor with a specialty', function () {
    $this->actingAs($this->admin)->post('/admin/users', [
        'name' => 'Synthetic Heart Doctor',
        'email' => 'heart.doctor@example.test',
        'roles' => ['doctor'],
        'branches' => [$this->branch->id],
        'department_id' => $this->cardiology->id,
    ])->assertOk();

    expect(User::query()->where('email', 'heart.doctor@example.test')->sole()->department_id)->toBe($this->cardiology->id);
});

it('keeps an existing doctor with no specialty editable and lets them stay without one', function () {
    expect($this->doctor->department_id)->toBeNull();

    $this->actingAs($this->admin)->put("/admin/users/{$this->doctor->id}", doctorPayload($this->doctor, ['name' => 'Renamed Doctor']))
        ->assertRedirect(route('admin.users.index'));

    expect($this->doctor->fresh()->name)->toBe('Renamed Doctor')->and($this->doctor->fresh()->department_id)->toBeNull();
    expect(AuditLog::query()->where('action', 'user.specialty_changed')->exists())->toBeFalse();
});

it('assigns, changes and clears a doctor specialty and audits each change', function () {
    $edit = fn (?int $department) => $this->actingAs($this->admin)
        ->put("/admin/users/{$this->doctor->id}", doctorPayload($this->doctor, ['department_id' => $department]))->assertRedirect();

    $edit($this->cardiology->id);
    expect($this->doctor->fresh()->department_id)->toBe($this->cardiology->id);

    $edit($this->paediatrics->id);
    expect($this->doctor->fresh()->department_id)->toBe($this->paediatrics->id);

    $edit(null);
    expect($this->doctor->fresh()->department_id)->toBeNull();

    $changes = AuditLog::query()->where('action', 'user.specialty_changed')->orderBy('id')->get();
    expect($changes)->toHaveCount(3)
        ->and($changes[1]->metadata['from_department_id'])->toBe($this->cardiology->id)
        ->and($changes[1]->metadata['to_department_id'])->toBe($this->paediatrics->id);
});

it('shows the saved specialty on the staff list', function () {
    $this->doctor->forceFill(['department_id' => $this->cardiology->id])->save();

    $rows = collect($this->actingAs($this->admin)->get('/admin/users')->viewData('page')['props']['users']['data']);

    expect($rows->firstWhere('id', $this->doctor->id)['department'])->toBe('Cardiology')
        ->and($rows->firstWhere('id', $this->reception->id)['department'])->toBeNull();
});

it('rejects a department that does not exist', function () {
    $this->actingAs($this->admin)->put("/admin/users/{$this->doctor->id}", doctorPayload($this->doctor, ['department_id' => 99999]))
        ->assertSessionHasErrors('department_id');

    expect($this->doctor->fresh()->department_id)->toBeNull();
});

it('saves no specialty for someone who is not a doctor, and clears it when the doctor role is removed', function () {
    $this->actingAs($this->admin)->post('/admin/users', [
        'name' => 'Synthetic Nurse', 'email' => 'n@example.test', 'roles' => ['nurse'],
        'branches' => [$this->branch->id], 'department_id' => $this->cardiology->id,
    ])->assertOk();
    expect(User::query()->where('email', 'n@example.test')->sole()->department_id)->toBeNull();

    $this->doctor->forceFill(['department_id' => $this->cardiology->id])->save();
    $this->actingAs($this->admin)->put("/admin/users/{$this->doctor->id}", doctorPayload($this->doctor, ['roles' => ['nurse'], 'department_id' => $this->cardiology->id]))
        ->assertRedirect();
    expect($this->doctor->fresh()->department_id)->toBeNull();
});

it('does not let an admin of another branch change the specialty of this branch\'s doctors', function () {
    $other = Branch::query()->create(['name' => 'Other', 'code' => 'BR9']);
    $outsideAdmin = User::factory()->withRoles('admin')->inBranch($other)->create();

    $this->actingAs($outsideAdmin)->put("/admin/users/{$this->doctor->id}", doctorPayload($this->doctor, ['branches' => [$other->id], 'department_id' => $this->cardiology->id]))
        ->assertNotFound();

    expect($this->doctor->fresh()->department_id)->toBeNull();
});

it('forbids non-admins from changing a specialty', function () {
    $this->actingAs($this->reception)->put("/admin/users/{$this->doctor->id}", doctorPayload($this->doctor, ['department_id' => $this->cardiology->id]))
        ->assertForbidden();

    expect($this->doctor->fresh()->department_id)->toBeNull();
});

it('shows the specialty beside the doctor on Reception\'s walk-in and booking selectors', function () {
    $other = $this->staff('doctor');
    $this->doctor->forceFill(['department_id' => $this->cardiology->id])->save();

    $this->actingAs($this->reception)->get(route('opd.walk-ins.create'))->assertOk()
        ->assertInertia(function (Assert $page) use ($other) {
            $page->component('hms/reception/WalkIn')->has('doctors', 2);
            $byId = collect($page->toArray()['props']['doctors'])->keyBy('id');
            expect($byId[(string) $this->doctor->id]['department'])->toBe('Cardiology')
                ->and($byId[(string) $this->doctor->id]['department_id'])->toBe((string) $this->cardiology->id)
                // Unassigned doctors keep the old "OPD" label and no department id.
                ->and($byId[(string) $other->id]['department'])->toBe('OPD')
                ->and($byId[(string) $other->id]['department_id'])->toBeNull();
        });

    $this->actingAs($this->reception)->get('/appointments/create')->assertOk()
        ->assertInertia(function (Assert $page) {
            $doctor = collect($page->toArray()['props']['doctors'])->firstWhere('id', (string) $this->doctor->id);
            expect($doctor['department'])->toBe('Cardiology')->and($doctor['department_id'])->toBe((string) $this->cardiology->id);
        });

    $this->actingAs($this->reception)->getJson('/doctors')->assertOk()
        ->assertJsonFragment(['id' => (string) $this->doctor->id, 'department' => 'Cardiology']);
});

it('only lists doctors from the reception user\'s own branches, with their specialty', function () {
    $other = $this->otherBranch();
    $elsewhere = $this->staff('doctor', $other);
    $elsewhere->forceFill(['department_id' => $this->paediatrics->id])->save();

    $ids = collect($this->actingAs($this->reception)->get(route('opd.walk-ins.create'))->viewData('page')['props']['doctors'])->pluck('id');

    expect($ids)->toContain((string) $this->doctor->id)->not->toContain((string) $elsewhere->id);
});

it('does not touch existing appointments or visits when a specialty changes', function () {
    $appointment = $this->appointmentAt('10:30');
    $encounter = $this->queued(1, '09:50');
    $before = [
        Appointment::query()->orderBy('id')->get()->map->getAttributes()->all(),
        Encounter::query()->orderBy('id')->get()->map->getAttributes()->all(),
    ];

    foreach ([$this->cardiology->id, $this->paediatrics->id, null] as $department) {
        $this->actingAs($this->admin)->put("/admin/users/{$this->doctor->id}", doctorPayload($this->doctor, ['department_id' => $department]))->assertRedirect();
    }

    $after = [
        Appointment::query()->orderBy('id')->get()->map->getAttributes()->all(),
        Encounter::query()->orderBy('id')->get()->map->getAttributes()->all(),
    ];
    expect($after)->toEqual($before)
        ->and($appointment->fresh()->doctor_id)->toBe($this->doctor->id)
        ->and($encounter->fresh()->doctor_id)->toBe($this->doctor->id);

    // ...and the doctor's queue still shows the visit.
    $this->actingAs($this->doctor)->getJson(route('opd.queue.poll'))->assertOk();
});

it('lets Reception check a patient in under the doctor after the specialty is assigned', function () {
    $patient = $this->patient();
    $this->actingAs($this->admin)->put("/admin/users/{$this->doctor->id}", doctorPayload($this->doctor, ['department_id' => $this->cardiology->id]))->assertRedirect();

    $this->actingAs($this->reception)->post(route('opd.walk-ins.store'), ['patient_id' => $patient->id, 'doctor_id' => $this->doctor->id])->assertRedirect();

    expect(Encounter::query()->where('patient_id', $patient->id)->sole()->doctor_id)->toBe($this->doctor->id);
});
