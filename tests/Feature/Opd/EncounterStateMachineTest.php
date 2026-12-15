<?php

use App\Enums\EncounterStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\User;
use App\Services\Opd\EncounterStateMachine;
use App\Services\Opd\InvalidEncounterTransition;

beforeEach(function () {
    $this->branch = Branch::query()->create(['name' => 'Main', 'code' => 'BR1']);
    $this->doctor = User::factory()->withRoles('doctor')->inBranch($this->branch)->create();
    $this->actingAs($this->doctor);
    $this->encounter = Encounter::factory()->create(['status' => EncounterStatus::Waiting, 'branch_id' => $this->branch->id]);
    $this->machine = app(EncounterStateMachine::class);
});

it('moves waiting to in_consult to completed and stamps times', function () {
    $e = $this->machine->callIn($this->encounter, $this->doctor);
    expect($e->status)->toBe(EncounterStatus::InConsult)->and($e->called_at)->not->toBeNull();

    $e = $this->machine->complete($e, $this->doctor);
    expect($e->status)->toBe(EncounterStatus::Completed)->and($e->completed_at)->not->toBeNull();
});

it('lets a doctor release an in-consult patient back to waiting', function () {
    $this->machine->callIn($this->encounter, $this->doctor);
    $e = $this->machine->release($this->encounter, $this->doctor);
    expect($e->status)->toBe(EncounterStatus::Waiting)->and($e->called_at)->toBeNull();
});

it('rejects invalid transitions', function () {
    expect(fn () => $this->machine->complete($this->encounter, $this->doctor))
        ->toThrow(InvalidEncounterTransition::class);

    $this->machine->callIn($this->encounter, $this->doctor);
    $this->machine->complete($this->encounter, $this->doctor);
    expect(fn () => $this->machine->callIn($this->encounter, $this->doctor))
        ->toThrow(InvalidEncounterTransition::class);
});

it('requires a reason to cancel and makes cancelled final', function () {
    expect(fn () => $this->machine->cancel($this->encounter, $this->doctor, '  '))
        ->toThrow(InvalidArgumentException::class);

    $e = $this->machine->cancel($this->encounter, $this->doctor, 'Patient left');
    expect($e->status)->toBe(EncounterStatus::Cancelled)->and($e->cancel_reason)->toBe('Patient left');
    expect(fn () => $this->machine->callIn($e, $this->doctor))->toThrow(InvalidEncounterTransition::class);
});

it('audits each transition with ids only', function () {
    $this->machine->callIn($this->encounter, $this->doctor);
    $row = AuditLog::query()->where('action', 'queue.called_in')->firstOrFail();
    expect((int) $row->entity_id)->toBe($this->encounter->id)->and((int) $row->user_id)->toBe($this->doctor->id);
});
