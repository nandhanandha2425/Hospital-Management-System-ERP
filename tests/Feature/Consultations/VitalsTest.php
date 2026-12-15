<?php

use App\Enums\EncounterStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\Vital;
use App\Services\Vitals\VitalsNotEditable;
use App\Services\Vitals\VitalsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = clinicWorld();
    $this->service = app(VitalsService::class);
    $this->actingAs($this->w['nurse']);
});

it('records vitals with who entered them and when', function () {
    $vital = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    expect($vital->recorded_by)->toBe($this->w['nurse']->id)
        ->and($vital->recorded_at)->not->toBeNull()
        ->and($vital->patient_id)->toBe($this->w['encounter']->patient_id)
        ->and($vital->bp_systolic)->toBe(120)
        ->and($vital->superseded_by_id)->toBeNull();
});

it('lets reception record vitals too', function () {
    $this->actingAs($this->w['reception']);
    $vital = $this->service->record($this->w['encounter'], validVitals(['pulse' => 80]), $this->w['reception']);

    expect($vital->recorded_by)->toBe($this->w['reception']->id);
});

it('does not let a doctor record vitals', function () {
    $this->actingAs($this->w['doctor']);

    expect(fn () => $this->service->record($this->w['encounter'], validVitals(), $this->w['doctor']))
        ->toThrow(AuthorizationException::class);
});

it('accepts the boundary values', function (array $data) {
    $vital = $this->service->record($this->w['encounter'], $data, $this->w['nurse']);
    expect($vital->exists)->toBeTrue();
})->with([
    'low bounds' => [['systolic' => 50, 'diastolic' => 30, 'pulse' => 20, 'temperature_c' => 30.0, 'weight_kg' => 0.3, 'height_cm' => 30, 'spo2' => 50]],
    'high bounds' => [['systolic' => 260, 'diastolic' => 160, 'pulse' => 250, 'temperature_c' => 45.0, 'weight_kg' => 400, 'height_cm' => 250, 'spo2' => 100]],
    'a single field' => [['pulse' => 64]],
]);

it('rejects values outside the supported ranges', function (array $data, string $field) {
    try {
        $this->service->record($this->w['encounter'], $data, $this->w['nurse']);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($field);
    }

    expect(Vital::query()->count())->toBe(0);
})->with([
    'systolic low' => [['systolic' => 49, 'diastolic' => 30], 'systolic'],
    'systolic high' => [['systolic' => 261, 'diastolic' => 100], 'systolic'],
    'diastolic low' => [['systolic' => 120, 'diastolic' => 29], 'diastolic'],
    'diastolic high' => [['systolic' => 260, 'diastolic' => 161], 'diastolic'],
    'pulse low' => [['pulse' => 19], 'pulse'],
    'pulse high' => [['pulse' => 251], 'pulse'],
    'temperature low' => [['temperature_c' => 29.9], 'temperature_c'],
    'temperature high' => [['temperature_c' => 45.1], 'temperature_c'],
    'weight low' => [['weight_kg' => 0.29], 'weight_kg'],
    'weight high' => [['weight_kg' => 400.01], 'weight_kg'],
    'height low' => [['height_cm' => 29], 'height_cm'],
    'height high' => [['height_cm' => 251], 'height_cm'],
    'spo2 low' => [['spo2' => 49], 'spo2'],
    'spo2 high' => [['spo2' => 101], 'spo2'],
    'not a number' => [['pulse' => 'fast'], 'pulse'],
]);

it('requires systolic above diastolic and both BP values together', function (array $data, string $field) {
    expect(fn () => $this->service->record($this->w['encounter'], $data, $this->w['nurse']))
        ->toThrow(ValidationException::class);

    try {
        $this->service->record($this->w['encounter'], $data, $this->w['nurse']);
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($field);
    }
})->with([
    'equal' => [['systolic' => 90, 'diastolic' => 90], 'diastolic'],
    'inverted' => [['systolic' => 80, 'diastolic' => 120], 'diastolic'],
    'systolic alone' => [['systolic' => 120], 'diastolic'],
    'diastolic alone' => [['diastolic' => 80], 'systolic'],
]);

it('requires at least one reading', function () {
    try {
        $this->service->record($this->w['encounter'], [], $this->w['nurse']);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('vitals');
    }
});

it('only records while the encounter is waiting or in consult', function () {
    foreach ([EncounterStatus::Completed, EncounterStatus::Cancelled] as $status) {
        $closed = Encounter::factory()->create([
            'branch_id' => $this->w['branch']->id,
            'doctor_id' => $this->w['doctor']->id,
            'status' => $status,
        ]);

        expect(fn () => $this->service->record($closed, validVitals(), $this->w['nurse']))
            ->toThrow(VitalsNotEditable::class);
    }

    $inConsult = Encounter::factory()->inConsult()->create(['branch_id' => $this->w['branch']->id, 'doctor_id' => $this->w['doctor']->id]);
    expect($this->service->record($inConsult, validVitals(), $this->w['nurse'])->exists)->toBeTrue();
});

it('edits in place within the window when the author corrects', function () {
    $vital = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    $this->travel(14)->minutes();
    $corrected = $this->service->correct($vital, validVitals(['pulse' => 90]), $this->w['nurse']);

    expect($corrected->id)->toBe($vital->id)
        ->and($corrected->pulse)->toBe(90)
        ->and(Vital::query()->count())->toBe(1)
        ->and($corrected->superseded_by_id)->toBeNull();
});

it('creates a new superseding row after the window and keeps the old one', function () {
    $vital = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    $this->travel(16)->minutes();
    $new = $this->service->correct($vital, validVitals(['pulse' => 90]), $this->w['nurse']);

    expect($new->id)->not->toBe($vital->id)
        ->and($new->pulse)->toBe(90)
        ->and($new->recorded_by)->toBe($this->w['nurse']->id);

    $old = Vital::query()->findOrFail($vital->id);
    expect($old->pulse)->toBe(72)
        ->and($old->superseded_by_id)->toBe($new->id)
        ->and(Vital::query()->count())->toBe(2);
});

it('creates a new row when someone else corrects, even inside the window', function () {
    $vital = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    $this->actingAs($this->w['reception']);
    $new = $this->service->correct($vital, validVitals(['spo2' => 95]), $this->w['reception']);

    expect($new->id)->not->toBe($vital->id)
        ->and($new->recorded_by)->toBe($this->w['reception']->id)
        ->and(Vital::query()->findOrFail($vital->id)->spo2)->toBe(98)
        ->and(Vital::query()->findOrFail($vital->id)->superseded_by_id)->toBe($new->id);
});

it('builds a correction chain and refuses to correct a superseded row', function () {
    $first = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);
    $this->travel(20)->minutes();
    $second = $this->service->correct($first, validVitals(['pulse' => 80]), $this->w['nurse']);
    $this->travel(20)->minutes();
    $third = $this->service->correct($second, validVitals(['pulse' => 85]), $this->w['nurse']);

    expect(Vital::query()->findOrFail($first->id)->superseded_by_id)->toBe($second->id)
        ->and(Vital::query()->findOrFail($second->id)->superseded_by_id)->toBe($third->id)
        ->and(Vital::query()->whereNull('superseded_by_id')->pluck('id')->all())->toBe([$third->id]);

    expect(fn () => $this->service->correct($first, validVitals(['pulse' => 99]), $this->w['nurse']))
        ->toThrow(VitalsNotEditable::class);
});

it('does not correct once the encounter is closed', function () {
    $vital = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);
    $this->w['encounter']->forceFill(['status' => EncounterStatus::Completed])->save();

    expect(fn () => $this->service->correct($vital, validVitals(['pulse' => 90]), $this->w['nurse']))
        ->toThrow(VitalsNotEditable::class);
});

it('validates corrections with the same ranges', function () {
    $vital = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    expect(fn () => $this->service->correct($vital, validVitals(['pulse' => 400]), $this->w['nurse']))
        ->toThrow(ValidationException::class);
});

it('audits recorded and corrected vitals with ids and field names only', function () {
    $vital = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);
    $this->service->correct($vital, validVitals(['pulse' => 91, 'spo2' => 97]), $this->w['nurse']);

    $recorded = AuditLog::query()->where('action', 'vitals.recorded')->firstOrFail();
    $corrected = AuditLog::query()->where('action', 'vitals.corrected')->firstOrFail();

    expect((int) $recorded->entity_id)->toBe($vital->id)
        ->and($recorded->user_id)->toBe($this->w['nurse']->id);

    $meta = $corrected->metadata;
    expect($meta['fields'])->toBe(['pulse', 'spo2'])
        ->and($meta['mode'])->toBe('edited_in_place')
        ->and($meta['encounter_id'])->toBe($this->w['encounter']->id);

    // No reading values leak into the audit rows.
    expect(json_encode([$recorded->metadata, $corrected->metadata]))->not->toContain('91')->not->toContain('36.8');
});

it('does not touch vitals in another branch', function () {
    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    Auth::forgetUser();
    $foreign = Encounter::factory()->create(['branch_id' => $other->id]);
    $this->actingAs($this->w['nurse']);

    expect(fn () => $this->service->record($foreign, validVitals(), $this->w['nurse']))
        ->toThrow(AuthorizationException::class);
});

it('honours a configured edit window', function () {
    config(['hms.vitals_edit_window_minutes' => 5]);
    $vital = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    $this->travel(6)->minutes();
    $new = $this->service->correct($vital, validVitals(['pulse' => 90]), $this->w['nurse']);

    expect($new->id)->not->toBe($vital->id);
});

it('reports who may edit in place', function () {
    $vital = $this->service->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    expect($this->service->canEditInPlace($vital, $this->w['nurse']))->toBeTrue()
        ->and($this->service->canEditInPlace($vital, $this->w['reception']))->toBeFalse();

    $this->travel(16)->minutes();
    expect($this->service->canEditInPlace($vital, $this->w['nurse']))->toBeFalse();
});
