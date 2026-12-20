<?php

use App\Enums\LabFlag;
use App\Enums\LabResultStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Exceptions\ImmutableLabResultException;
use App\Models\LabResult;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/helpers.php';

/*
| Approval and release are separate (docs/lab-results.md, "Release to the patient"):
| a second lab technician's approval shows a result to doctors; only the treating
| doctor's release shows it in the patient portal. Synthetic data only.
*/

beforeEach(function () {
    $this->w = labWorld();
});

/** Entered by the technician and approved by the senior technician over HTTP. */
function readyToRelease(string $value = '14.2'): LabResult
{
    $w = test()->w;
    $item = receivedItem();
    test()->actingAs($w['tech'])->post(route('lab.results.store', $item), ['value' => $value])->assertRedirect();
    $result = LabResult::query()->where('lab_order_item_id', $item->id)->latest('version')->firstOrFail();
    test()->actingAs($w['senior'])->post(route('lab.results.approve', $result))->assertRedirect();

    return $result->fresh();
}

/* ------------------------------- who ------------------------------- */

it('lets the treating doctor release an approved result and records who and when', function () {
    $result = readyToRelease();
    expect($result->status)->toBe(LabResultStatus::Approved)->and($result->released_at)->toBeNull();

    $this->travel(5)->minutes();
    $this->actingAs($this->w['doctor'])
        ->from(route('lab.results.mine'))
        ->post(route('lab.results.release', $result), ['released_by' => $this->w['otherDoctor']->id, 'released_at' => '2020-01-01'])
        ->assertRedirect(route('lab.results.mine'))
        ->assertSessionHasNoErrors();

    $fresh = $result->fresh();
    expect($fresh->released_by)->toBe($this->w['doctor']->id)
        ->and($fresh->released_at?->toIso8601String())->toBe(now()->startOfSecond()->toIso8601String())
        ->and($fresh->status)->toBe(LabResultStatus::Approved)
        ->and($fresh->item->doctor_viewed_at)->not->toBeNull();

    $audit = AuditLog::query()->where('action', 'lab.result.released')->sole();
    expect($audit->user_id)->toBe($this->w['doctor']->id)
        ->and($audit->entity_id)->toBe((string) $result->id)
        ->and($audit->metadata)->toMatchArray(['version' => 1, 'approved_by' => $this->w['senior']->id, 'released_by' => $this->w['doctor']->id]);
});

it('refuses to release for anyone but the treating doctor', function (string $who) {
    $result = readyToRelease();

    $this->actingAs($this->w[$who])->post(route('lab.results.release', $result))->assertForbidden();

    expect($result->fresh()->released_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'lab.result.released')->count())->toBe(0);
})->with(['otherDoctor', 'tech', 'senior', 'nurse', 'reception', 'billing', 'pharmacist', 'admin']);

it('sends a guest to sign in and treats another branch as not found', function () {
    $result = readyToRelease();
    Auth::forgetUser();
    $this->post(route('lab.results.release', $result))->assertRedirect(route('login'));

    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    $farDoctor = User::factory()->withRoles('doctor')->inBranch($other)->create();
    $this->actingAs($farDoctor)->post(route('lab.results.release', $result))->assertNotFound();

    expect($result->fresh()->released_at)->toBeNull();
});

/* ------------------------------- what ------------------------------- */

it('releases only the current approved version', function () {
    $item = receivedItem();
    $this->actingAs($this->w['tech'])->post(route('lab.results.store', $item), ['value' => '14.2']);
    $entered = LabResult::query()->where('lab_order_item_id', $item->id)->sole();

    // Not approved yet: a conflict, never a release.
    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $entered))->assertSessionHasErrors('conflict');
    $this->actingAs($this->w['doctor'])->postJson(route('lab.results.release', $entered))->assertStatus(409);

    // Returned by the approver: still a conflict.
    $this->actingAs($this->w['senior'])->post(route('lab.results.return', $entered), ['reason' => 'Haemolysed sample'])->assertRedirect();
    $this->actingAs($this->w['doctor'])->postJson(route('lab.results.release', $entered))->assertStatus(409);

    expect(LabResult::query()->whereNotNull('released_at')->count())->toBe(0);
});

it('waits for a pending correction before releasing, and a correction needs its own release', function () {
    $v1 = readyToRelease('14.2');
    $item = $v1->item;

    // The lab enters a correction: the doctor still sees v1 but cannot release it now.
    $this->actingAs($this->w['tech'])->post(route('lab.results.amend', $item), ['value' => '6.5', 'amend_reason' => 'Wrong tube label'])->assertRedirect();
    $this->actingAs($this->w['doctor'])->getJson(route('lab.results.for-encounter', $this->w['encounter']))
        ->assertJsonPath('results.0.result.value', '14.2')
        ->assertJsonPath('results.0.correction_pending', true)
        ->assertJsonPath('results.0.can_release', false)
        ->assertJsonPath('results.0.release_url', null);
    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $v1))
        ->assertSessionHasErrors(['conflict' => 'The lab is correcting this result. Release it after the correction is approved.']);
    expect($v1->fresh()->released_at)->toBeNull();

    // Approved correction: v1 is superseded, v2 waits for the doctor's release.
    $v2 = LabResult::query()->where('lab_order_item_id', $item->id)->where('version', 2)->sole();
    $this->actingAs($this->w['senior2'])->post(route('lab.results.approve', $v2))->assertRedirect();
    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $v1))->assertSessionHasErrors('conflict');
    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $v2->fresh()))->assertSessionHasNoErrors();

    expect($v1->fresh()->status)->toBe(LabResultStatus::Superseded)
        ->and($v1->fresh()->released_at)->toBeNull()
        ->and($v2->fresh()->released_by)->toBe($this->w['doctor']->id);
});

it('keeps an earlier release on the superseded version and asks again for the corrected one', function () {
    $v1 = readyToRelease('14.2');
    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $v1))->assertSessionHasNoErrors();

    $this->actingAs($this->w['tech'])->post(route('lab.results.amend', $v1->item), ['value' => '15.1', 'amend_reason' => 'Analyser recalibrated'])->assertRedirect();
    $v2 = LabResult::query()->where('lab_order_item_id', $v1->lab_order_item_id)->where('version', 2)->sole();
    $this->actingAs($this->w['senior'])->post(route('lab.results.approve', $v2))->assertRedirect();

    expect($v1->fresh()->status)->toBe(LabResultStatus::Superseded)
        ->and($v1->fresh()->released_by)->toBe($this->w['doctor']->id)
        ->and($v2->fresh()->released_at)->toBeNull();

    $this->actingAs($this->w['doctor'])->get(route('lab.results.mine'))->assertInertia(fn (Assert $page) => $page
        ->has('to_release', 1)
        ->where('to_release.0.result.id', (string) $v2->id)
        ->where('to_release.0.result.amended', true)
        ->where('to_release.0.viewed', false));
});

it('releases once: a second click changes nothing', function () {
    $result = readyToRelease();
    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $result))->assertSessionHasNoErrors();
    $first = $result->fresh()->released_at;

    $this->travel(10)->minutes();
    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $result))->assertSessionHasNoErrors();

    expect($result->fresh()->released_at?->equalTo($first))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'lab.result.released')->count())->toBe(1);
});

/* ---------------------------- model guard ---------------------------- */

it('never lets a release be changed, undone or put on a result that is not approved', function () {
    $result = readyToRelease();
    $doctor = $this->w['doctor'];

    expect(fn () => $result->fresh()->forceFill(['released_by' => $doctor->id])->save())
        ->toThrow(ImmutableLabResultException::class, 'must record who released the result and when');

    $result->fresh()->forceFill(['released_by' => $doctor->id, 'released_at' => now()])->save();

    expect(fn () => $result->fresh()->forceFill(['released_by' => $this->w['otherDoctor']->id])->save())->toThrow(ImmutableLabResultException::class)
        ->and(fn () => $result->fresh()->forceFill(['released_by' => null, 'released_at' => null])->save())->toThrow(ImmutableLabResultException::class)
        ->and(fn () => $result->fresh()->forceFill(['released_at' => now()->addDay()])->save())->toThrow(ImmutableLabResultException::class);

    $item = receivedItem();
    expect(fn () => LabResult::factory()->create([
        'branch_id' => $item->branch_id, 'lab_order_item_id' => $item->id, 'released_by' => $doctor->id, 'released_at' => now(),
    ]))->toThrow(ImmutableLabResultException::class, 'Only an approved lab result can be released');

    $entered = LabResult::factory()->create(['branch_id' => $item->branch_id, 'lab_order_item_id' => $item->id]);
    expect(fn () => $entered->forceFill(['released_by' => $doctor->id, 'released_at' => now()])->save())
        ->toThrow(ImmutableLabResultException::class);
});

/* ------------------------------ screens ------------------------------ */

it('shows the release state and button to the treating doctor only', function () {
    $result = readyToRelease('6.1');

    $this->actingAs($this->w['doctor'])->getJson(route('lab.results.for-encounter', $this->w['encounter']))
        ->assertOk()
        ->assertJsonPath('results.0.result.critical', true)
        ->assertJsonPath('results.0.released', false)
        ->assertJsonPath('results.0.can_release', true)
        ->assertJsonPath('results.0.release_url', route('lab.results.release', $result, false));

    // Another doctor in the branch may read the result but gets no button.
    $this->actingAs($this->w['otherDoctor'])->getJson(route('lab.results.for-encounter', $this->w['encounter']))
        ->assertOk()
        ->assertJsonPath('results.0.can_release', false)
        ->assertJsonPath('results.0.release_url', null);

    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $result));

    $this->actingAs($this->w['doctor'])->get(route('lab.results.show', $result->item))
        ->assertInertia(fn (Assert $page) => $page->component('hms/lab/ResultShow')
            ->where('item.released', true)
            ->where('item.can_release', false)
            ->where('item.result.released_by', $this->w['doctor']->name));

    // Lab staff see who released it in the history.
    $this->actingAs($this->w['senior'])->get(route('lab.results.show', $result->item))
        ->assertInertia(fn (Assert $page) => $page->where('view', 'laboratory')
            ->where('item.versions.0.released_by', $this->w['doctor']->name));
});

it('lists the doctor\'s own patients\' results to release, critical first, and recent releases', function () {
    $normal = readyToRelease('14.2');
    $this->travel(1)->minutes();
    $critical = readyToRelease('6.1');
    $this->travel(1)->minutes();
    $done = readyToRelease('15.0');
    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $done));

    $this->actingAs($this->w['doctor'])->get(route('lab.results.mine'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('hms/lab/MyResults')
            ->has('to_release', 2)
            ->where('to_release.0.result.id', (string) $critical->id)
            ->where('to_release.0.result.flag', LabFlag::CriticalLow->value)
            ->where('to_release.0.patient.uhid', $this->w['encounter']->patient->uhid)
            ->where('to_release.0.can_release', true)
            ->where('to_release.1.result.id', (string) $normal->id)
            ->has('released', 1)
            ->where('released.0.result.id', (string) $done->id)
            ->where('released.0.result.released_by', $this->w['doctor']->name));

    expect(AuditLog::query()->where('action', 'lab.results.inbox.viewed')->where('user_id', $this->w['doctor']->id)->count())->toBe(1);

    // Another doctor sees none of them; lab staff and others have no inbox.
    $this->actingAs($this->w['otherDoctor'])->get(route('lab.results.mine'))
        ->assertInertia(fn (Assert $page) => $page->where('to_release', [])->where('released', []));
    foreach (['tech', 'senior', 'nurse', 'reception', 'admin'] as $who) {
        $this->actingAs($this->w[$who])->get(route('lab.results.mine'))->assertForbidden();
    }
});

it('counts results to release on the doctor dashboard', function () {
    $first = readyToRelease();
    readyToRelease('15.5');

    $this->actingAs($this->w['doctor'])->get(route('dashboard.doctor'))
        ->assertInertia(fn (Assert $page) => $page->where('stats.results_to_release', 2)->where('stats.results_ready', 2));

    $this->actingAs($this->w['doctor'])->post(route('lab.results.release', $first));

    $this->actingAs($this->w['doctor'])->get(route('dashboard.doctor'))
        ->assertInertia(fn (Assert $page) => $page->where('stats.results_to_release', 1)->where('stats.results_ready', 1));
});
