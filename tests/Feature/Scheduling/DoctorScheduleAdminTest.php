<?php

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\DoctorSchedule;
use App\Services\Scheduling\SlotGenerator;
use Carbon\CarbonImmutable;
use Inertia\Inertia;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW, 'UTC'));
    $this->branch = F::branch();
    $this->admin = F::user('admin');
    $this->doctor = F::doctor();
});

function windowBody(array $overrides = []): array
{
    return $overrides + [
        'doctor_id' => test()->doctor->id,
        'weekday' => 1,
        'start_time' => '09:00',
        'end_time' => '13:00',
        'slot_minutes' => 15,
    ];
}

it('creates a window, stores wall-clock times and audits it with IDs only', function () {
    $response = $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['valid_from' => '2027-01-01']))
        ->assertCreated()
        ->assertJsonPath('data.start_time', '09:00')
        ->assertJsonPath('data.valid_from', '2027-01-01');

    $schedule = DoctorSchedule::query()->sole();
    expect($schedule->start_time)->toBe('09:00:00')
        ->and($schedule->branch_id)->toBe($this->branch->id)
        ->and($schedule->is_active)->toBeTrue();

    $entry = AuditLog::query()->where('action', 'doctor_schedule.created')->sole();
    expect($entry->entity_id)->toBe((string) $schedule->id)
        ->and($entry->user_id)->toBe($this->admin->id)
        ->and($entry->metadata['doctor_id'])->toBe($this->doctor->id)
        ->and(json_encode($entry->getAttributes()))->not->toContain($this->doctor->name);
    expect($response->json('data.id'))->toBe((string) $schedule->id);
});

it('generates slots from a newly created window', function () {
    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['weekday' => F::WEEKDAY, 'end_time' => '10:00']))->assertCreated();

    expect(app(SlotGenerator::class)->forDoctorOnDate($this->doctor->id, F::DAY))->toHaveCount(4);
});

it('allows split sessions and windows with disjoint validity periods', function () {
    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody())->assertCreated();
    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['start_time' => '13:00', 'end_time' => '16:00']))->assertCreated();
    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['start_time' => '09:00', 'valid_from' => '2027-02-01']))
        ->assertStatus(422); // still overlaps the open-ended morning window

    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['weekday' => 2, 'valid_to' => '2026-12-31']))->assertCreated();
    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['weekday' => 2, 'valid_from' => '2027-01-01']))->assertCreated();

    expect(DoctorSchedule::query()->count())->toBe(4);
});

it('rejects overlapping windows of the same doctor and weekday', function (string $start, string $end) {
    F::schedule($this->doctor, ['weekday' => 1, 'start_time' => '09:00:00', 'end_time' => '13:00:00']);

    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['start_time' => $start, 'end_time' => $end]))
        ->assertStatus(422)->assertJsonValidationErrors('start_time');

    expect(DoctorSchedule::query()->count())->toBe(1);
})->with([
    'same window' => ['09:00', '13:00'],
    'inside' => ['10:00', '11:00'],
    'overlapping the start' => ['08:00', '09:30'],
    'overlapping the end' => ['12:45', '14:00'],
    'around it' => ['08:00', '14:00'],
]);

it('allows touching windows, other weekdays, other doctors and ignores inactive windows when checking overlap', function () {
    F::schedule($this->doctor, ['weekday' => 1, 'start_time' => '09:00:00', 'end_time' => '13:00:00']);
    F::schedule($this->doctor, ['weekday' => 3, 'start_time' => '09:00:00', 'end_time' => '13:00:00', 'is_active' => false]);
    $other = F::doctor();

    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['start_time' => '13:00', 'end_time' => '14:00']))->assertCreated();
    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['weekday' => 2]))->assertCreated();
    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['doctor_id' => $other->id]))->assertCreated();
    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['weekday' => 3]))->assertCreated();
});

it('validates the window', function (array $overrides, string $field) {
    $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody($overrides))->assertStatus(422)->assertJsonValidationErrors($field);
})->with([
    'bad weekday' => [['weekday' => 7], 'weekday'],
    'bad time format' => [['start_time' => '9am'], 'start_time'],
    'end before start' => [['start_time' => '13:00', 'end_time' => '09:00'], 'end_time'],
    'tiny slots' => [['slot_minutes' => 1], 'slot_minutes'],
    'window not divisible by the slot length' => [['end_time' => '09:50'], 'slot_minutes'],
    'valid_to before valid_from' => [['valid_from' => '2027-02-01', 'valid_to' => '2027-01-01'], 'valid_to'],
    'missing doctor' => [['doctor_id' => null], 'doctor_id'],
]);

it('accepts only active doctors of the admin\'s branch', function () {
    $nurse = F::user('nurse');
    $elsewhere = F::doctor(F::branch('BR2'));
    $inactive = F::doctor();
    $inactive->forceFill(['is_active' => false])->save();

    foreach ([$nurse, $elsewhere, $inactive] as $notADoctorHere) {
        $this->actingAs($this->admin)->postJson('/admin/doctor-schedules', windowBody(['doctor_id' => $notADoctorHere->id]))
            ->assertStatus(422)->assertJsonValidationErrors('doctor_id');
    }

    expect(DoctorSchedule::query()->count())->toBe(0);
});

it('updates a window, may keep its own time, and audits the changed field names only', function () {
    $schedule = F::schedule($this->doctor, ['weekday' => 1, 'start_time' => '09:00:00', 'end_time' => '13:00:00']);

    $this->actingAs($this->admin)->putJson("/admin/doctor-schedules/{$schedule->id}", windowBody(['slot_minutes' => 20, 'end_time' => '12:00']))
        ->assertOk()->assertJsonPath('data.slot_minutes', 20);

    $entry = AuditLog::query()->where('action', 'doctor_schedule.updated')->sole();
    expect($entry->metadata['fields'])->toEqualCanonicalizing(['end_time', 'slot_minutes'])
        ->and($schedule->fresh()->end_time)->toBe('12:00:00');

    // Unchanged save: no audit noise.
    $this->actingAs($this->admin)->putJson("/admin/doctor-schedules/{$schedule->id}", windowBody(['slot_minutes' => 20, 'end_time' => '12:00']))->assertOk();
    expect(AuditLog::query()->where('action', 'doctor_schedule.updated')->count())->toBe(1);
});

it('rejects an update that would overlap another window', function () {
    F::schedule($this->doctor, ['weekday' => 1, 'start_time' => '09:00:00', 'end_time' => '13:00:00']);
    $evening = F::schedule($this->doctor, ['weekday' => 1, 'start_time' => '16:00:00', 'end_time' => '19:00:00']);

    $this->actingAs($this->admin)->putJson("/admin/doctor-schedules/{$evening->id}", windowBody(['start_time' => '12:00', 'end_time' => '19:00']))
        ->assertStatus(422)->assertJsonValidationErrors('start_time');
    expect($evening->fresh()->start_time)->toBe('16:00:00');
});

it('deactivates a window, audits it, and leaves existing appointments untouched', function () {
    $schedule = F::schedule($this->doctor);
    $appointment = Appointment::factory()->create([
        'doctor_id' => $this->doctor->id, 'patient_id' => F::patient()->id,
        'slot_start' => CarbonImmutable::parse(F::at('09:00')), 'slot_end' => CarbonImmutable::parse(F::at('09:15')),
    ]);

    $this->actingAs($this->admin)->postJson("/admin/doctor-schedules/{$schedule->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

    expect($schedule->fresh()->is_active)->toBeFalse()
        ->and(AuditLog::query()->where('action', 'doctor_schedule.deactivated')->count())->toBe(1)
        ->and($appointment->fresh()->slot_lock)->not->toBeNull()
        ->and(app(SlotGenerator::class)->forDoctorOnDate($this->doctor->id, F::DAY))->toBeEmpty();

    // Deactivating again is a no-op and is not audited twice.
    $this->actingAs($this->admin)->postJson("/admin/doctor-schedules/{$schedule->id}/deactivate")->assertOk();
    expect(AuditLog::query()->where('action', 'doctor_schedule.deactivated')->count())->toBe(1);
});

it('refuses to reactivate a window that now overlaps an active one', function () {
    $old = F::schedule($this->doctor, ['weekday' => 1, 'is_active' => false]);
    F::schedule($this->doctor, ['weekday' => 1]);

    $this->actingAs($this->admin)->putJson("/admin/doctor-schedules/{$old->id}", windowBody(['is_active' => true, 'start_time' => '09:00:00' === '' ? '' : '10:00']))
        ->assertStatus(422);
    expect($old->fresh()->is_active)->toBeFalse();
});

it('reactivates a window through the update endpoint', function () {
    $old = F::schedule($this->doctor, ['weekday' => 1, 'is_active' => false]);

    $this->actingAs($this->admin)->putJson("/admin/doctor-schedules/{$old->id}", windowBody(['is_active' => true]))->assertOk();

    expect($old->fresh()->is_active)->toBeTrue();
});

it('lists only the admin\'s branch and 404s on another branch\'s schedule', function () {
    $mine = F::schedule($this->doctor);
    $other = F::branch('BR2');
    $foreignDoctor = F::doctor($other);
    $foreign = F::asSystem(fn () => F::schedule($foreignDoctor, [], $other));

    $ids = collect($this->actingAs($this->admin)->getJson('/admin/doctor-schedules')->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toBe([(string) $mine->id]);

    $this->actingAs($this->admin)->putJson("/admin/doctor-schedules/{$foreign->id}", windowBody())->assertNotFound();
    $this->actingAs($this->admin)->postJson("/admin/doctor-schedules/{$foreign->id}/deactivate")->assertNotFound();
    expect($foreign->fresh()->is_active)->toBeTrue();
});

it('renders the schedule editor through Inertia', function () {
    $schedule = F::schedule($this->doctor);

    $this->actingAs($this->admin)->get('/admin/doctor-schedules', ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion()])
        ->assertOk()
        ->assertJsonPath('component', 'hms/admin/DoctorSchedules')
        ->assertJsonPath('props.doctors.0.id', (string) $this->doctor->id)
        ->assertJsonPath('props.schedules.0.id', (string) $schedule->id)
        ->assertJsonPath('props.endpoints.store', url('/admin/doctor-schedules'));
});
