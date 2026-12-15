<?php

use App\Enums\EncounterStatus;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\Vital;
use App\Services\Vitals\VitalsService;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = clinicWorld();
    $this->url = "/encounters/{$this->w['encounter']->id}/vitals";
});

it('lets a nurse and reception record vitals and stores who entered them', function (string $who) {
    $this->actingAs($this->w[$who])->postJson($this->url, validVitals())
        ->assertCreated()
        ->assertJsonPath('vital.entered_by.name', $this->w[$who]->name)
        ->assertJsonPath('vital.systolic', 120);

    expect(Vital::query()->firstOrFail()->recorded_by)->toBe($this->w[$who]->id);
})->with(['nurse', 'reception']);

it('refuses vitals entry to doctors, admin and billing', function (string $who) {
    $this->actingAs($this->w[$who])->postJson($this->url, validVitals())->assertForbidden();

    expect(Vital::query()->count())->toBe(0);
})->with(['doctor', 'admin', 'billing']);

it('redirects back for a normal form post', function () {
    $this->actingAs($this->w['nurse'])->from('/vitals/queue')->post($this->url, validVitals())->assertRedirect('/vitals/queue');
});

it('validates ranges on the endpoint with field-keyed errors', function () {
    $this->actingAs($this->w['nurse'])
        ->postJson($this->url, validVitals(['systolic' => 300, 'pulse' => 5, 'temperature_c' => 50]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['systolic', 'pulse', 'temperature_c']);

    $this->actingAs($this->w['nurse'])->postJson($this->url, ['systolic' => 90, 'diastolic' => 95])
        ->assertStatus(422)->assertJsonValidationErrors('diastolic');
    $this->actingAs($this->w['nurse'])->postJson($this->url, [])->assertStatus(422)->assertJsonValidationErrors('vitals');

    expect(Vital::query()->count())->toBe(0);
});

it('rejects vitals for a closed encounter with a conflict', function () {
    $this->w['encounter']->forceFill(['status' => EncounterStatus::Completed])->save();

    $this->actingAs($this->w['nurse'])->postJson($this->url, validVitals())->assertStatus(409);
});

it('returns 404 for an encounter in another branch', function () {
    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    Auth::forgetUser();
    $foreign = Encounter::factory()->create(['branch_id' => $other->id]);

    $this->actingAs($this->w['nurse'])->postJson("/encounters/{$foreign->id}/vitals", validVitals())->assertNotFound();
});

it('redirects guests to login', function () {
    $this->post($this->url, validVitals())->assertRedirect('/login');
    $this->put('/vitals/1', validVitals())->assertRedirect('/login');
    $this->get('/vitals/queue')->assertRedirect('/login');
});

it('corrects in place within the window and by a new row after it, over HTTP', function () {
    $this->actingAs($this->w['nurse']);
    $id = $this->postJson($this->url, validVitals())->json('vital.id');

    $this->putJson("/vitals/{$id}", validVitals(['pulse' => 88]))
        ->assertOk()->assertJsonPath('vital.id', $id)->assertJsonPath('vital.pulse', 88);
    expect(Vital::query()->count())->toBe(1);

    $this->travel(16)->minutes();
    $response = $this->putJson("/vitals/{$id}", validVitals(['pulse' => 92]))->assertOk();

    expect($response->json('vital.id'))->not->toBe($id)
        ->and(Vital::query()->count())->toBe(2)
        ->and(Vital::query()->findOrFail($id)->superseded_by_id)->toBe((int) $response->json('vital.id'))
        ->and(Vital::query()->findOrFail($id)->pulse)->toBe(88);

    // The old row is superseded and cannot be corrected again.
    $this->putJson("/vitals/{$id}", validVitals(['pulse' => 70]))->assertStatus(409);
});

it('refuses vitals corrections to doctors, admin and billing and validates ranges', function () {
    $vital = app(VitalsService::class)->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    foreach (['doctor', 'admin', 'billing'] as $who) {
        $this->actingAs($this->w[$who])->putJson("/vitals/{$vital->id}", validVitals(['pulse' => 70]))->assertForbidden();
    }

    $this->actingAs($this->w['reception'])->putJson("/vitals/{$vital->id}", validVitals(['pulse' => 999]))
        ->assertStatus(422)->assertJsonValidationErrors('pulse');
    expect($vital->fresh()->pulse)->toBe(72);
});

it('lets reception correct a nurse entry through a superseding row', function () {
    $vital = app(VitalsService::class)->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    $this->actingAs($this->w['reception'])->putJson("/vitals/{$vital->id}", validVitals(['pulse' => 70]))
        ->assertOk()->assertJsonPath('vital.entered_by.role', 'receptionist');

    expect($vital->fresh()->superseded_by_id)->not->toBeNull()->and($vital->fresh()->pulse)->toBe(72);
});

/* ------------------------------ queue ----------------------------- */

it('lists today\'s waiting encounters, those without vitals first', function () {
    $branch = $this->w['branch'];
    $make = fn (array $attrs = []) => Encounter::factory()->create(array_merge([
        'branch_id' => $branch->id, 'doctor_id' => $this->w['doctor']->id, 'checked_in_at' => now()->subMinutes(5),
    ], $attrs));

    $withVitals = $make(['checked_in_at' => now()->subMinutes(40)]);
    $oldest = $make(['checked_in_at' => now()->subMinutes(30)]);
    $newer = $make(['checked_in_at' => now()->subMinutes(10)]);
    $inConsult = Encounter::factory()->inConsult()->create(['branch_id' => $branch->id, 'doctor_id' => $this->w['doctor']->id]);
    $yesterday = $make(['token_date' => now()->subDay()->toDateString()]);
    app(VitalsService::class)->record($withVitals, validVitals(), $this->w['nurse']);
    $this->actingAs($this->w['nurse']);

    $this->get('/vitals/queue')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('hms/nurse/VitalsQueue', false)
        ->where('queue', function ($queue) use ($withVitals, $oldest, $newer, $inConsult, $yesterday) {
            $ids = collect($queue)->pluck('encounter_id')->all();

            // No vitals first (longest wait first), then the encounter that already has vitals.
            expect($ids)->toBe([
                (string) $oldest->id,
                (string) $newer->id,
                (string) $this->w['encounter']->id,
                (string) $withVitals->id,
            ])->and($ids)->not->toContain((string) $inConsult->id)->not->toContain((string) $yesterday->id);

            return true;
        })
        ->where('queue.0.vitals', null)
        ->where('queue.3.vitals.entered_by.name', $this->w['nurse']->name)
        ->where('endpoints.save_vitals', '/encounters/{encounter}/vitals')
    );
});

it('marks vitals the viewer may still edit in place', function () {
    app(VitalsService::class)->record($this->w['encounter'], validVitals(), $this->w['nurse']);

    $this->actingAs($this->w['nurse'])->get('/vitals/queue')
        ->assertInertia(fn (Assert $page) => $page->where('queue.0.vitals.editable_in_place', true));
    $this->actingAs($this->w['reception'])->get('/vitals/queue')
        ->assertInertia(fn (Assert $page) => $page->where('queue.0.vitals.editable_in_place', false));
});

it('shows the queue to nurse, reception and doctor but not admin or billing', function (string $who, int $status) {
    $this->actingAs($this->w[$who])->get('/vitals/queue')->assertStatus($status);
})->with([
    ['nurse', 200],
    ['reception', 200],
    ['doctor', 200],
    ['admin', 403],
    ['billing', 403],
]);

it('keeps another branch\'s encounters out of the queue', function () {
    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    Auth::forgetUser();
    Encounter::factory()->create(['branch_id' => $other->id]);

    $this->actingAs($this->w['nurse'])->get('/vitals/queue')
        ->assertInertia(fn (Assert $page) => $page->has('queue', 1));
});
