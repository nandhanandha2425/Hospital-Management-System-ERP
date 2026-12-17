<?php

use App\Enums\LabItemStatus;
use App\Enums\LabResultStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\User;
use App\Services\Lab\ResultService;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = labWorld();
});

function enteredVia(User $by, string $value = '14.2'): LabResult
{
    $item = receivedItem();
    test()->actingAs($by)->post(route('lab.results.store', $item), ['value' => $value])->assertRedirect();

    return LabResult::query()->where('lab_order_item_id', $item->id)->latest('version')->firstOrFail();
}

function approvedVia(string $value = '14.2'): LabResult
{
    $r = enteredVia(test()->w['tech'], $value);
    test()->actingAs(test()->w['senior'])->post(route('lab.results.approve', $r))->assertRedirect();

    return $r->fresh();
}

function foreignItem(): LabOrderItem
{
    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    Auth::forgetUser();

    return LabOrderItem::factory()->status(LabItemStatus::Received)->create(['branch_id' => $other->id]);
}

/* ------------------------------- entry ------------------------------- */

it('shows the entry page with received items to technicians', function () {
    $item = receivedItem();
    LabOrderItem::factory()->status(LabItemStatus::Collected)->create(['branch_id' => $this->w['branch']->id, 'lab_order_id' => $this->w['order']->id]);

    $this->actingAs($this->w['tech'])->get(route('lab.results.entry'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('hms/lab/ResultEntry')
            ->has('items', 1)
            ->where('items.0.item_id', (string) $item->id)
            ->where('items.0.test.ref_range', '13.00 - 17.00')
            ->where('items.0.store_url', route('lab.results.store', $item, false)));
});

it('stores a result and ignores a client-supplied flag, unit or entrant', function () {
    $item = receivedItem();

    $this->actingAs($this->w['tech'])->post(route('lab.results.store', $item), [
        'value' => '5', 'flag' => 'normal', 'unit' => 'mg', 'entered_by' => $this->w['senior']->id, 'status' => 'approved',
    ])->assertRedirect();

    $r = LabResult::query()->sole();
    expect($r->flag->value)->toBe('critical_low')
        ->and($r->unit)->toBe('g/dL')
        ->and($r->entered_by)->toBe($this->w['tech']->id)
        ->and($r->status)->toBe(LabResultStatus::Entered);
});

it('validates the value', function () {
    $item = receivedItem();

    $this->actingAs($this->w['tech'])->post(route('lab.results.store', $item), ['value' => 'high'])->assertSessionHasErrors('value');
    $this->actingAs($this->w['tech'])->post(route('lab.results.store', $item), [])->assertSessionHasErrors('value');
    expect(LabResult::query()->count())->toBe(0);
});

it('answers a conflict when the item is no longer awaiting entry', function () {
    $item = receivedItem();
    $this->actingAs($this->w['tech'])->post(route('lab.results.store', $item), ['value' => '14'])->assertRedirect();

    $this->actingAs($this->w['senior'])->postJson(route('lab.results.store', $item), ['value' => '15'])->assertStatus(409);
    expect(LabResult::query()->count())->toBe(1);
});

it('denies the entry page and storing to non-lab roles', function (string $who) {
    $item = receivedItem();

    $this->actingAs($this->w[$who])->get(route('lab.results.entry'))->assertForbidden();
    $this->actingAs($this->w[$who])->post(route('lab.results.store', $item), ['value' => '14'])->assertForbidden();
    expect(LabResult::query()->count())->toBe(0);
})->with(['doctor', 'nurse', 'reception', 'billing', 'pharmacist', 'admin']);

it('returns 404 for another branch\'s item', function () {
    $foreign = foreignItem();

    $this->actingAs($this->w['tech'])->post(route('lab.results.store', $foreign), ['value' => '14'])->assertNotFound();
    $this->actingAs($this->w['doctor'])->get(route('lab.results.show', $foreign))->assertNotFound();
    expect(LabResult::acrossBranches()->count())->toBe(0);
});

it('redirects guests to login', function () {
    $item = receivedItem();

    $this->get(route('lab.results.entry'))->assertRedirect('/login');
    $this->post(route('lab.results.store', $item), ['value' => '14'])->assertRedirect('/login');
    $this->getJson(route('lab.results.for-encounter', $this->w['encounter']))->assertUnauthorized();
});

/* ------------------------------ approval ----------------------------- */

it('shows the approval queue with the entrant; own entries have no approve ability', function () {
    $mine = enteredVia($this->w['senior']);
    $theirs = enteredVia($this->w['tech']);

    $this->actingAs($this->w['senior'])->get(route('lab.results.approval-queue'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('hms/lab/ApprovalQueue')
            ->has('results', 2)
            ->where('results', fn ($rows) => collect($rows)->firstWhere('result.id', (string) $mine->id)['can_approve'] === false
                && collect($rows)->firstWhere('result.id', (string) $mine->id)['entered_by_me'] === true
                && collect($rows)->firstWhere('result.id', (string) $theirs->id)['can_approve'] === true
                && collect($rows)->firstWhere('result.id', (string) $theirs->id)['result']['entered_by'] === $this->w['tech']->name));
});

it('refuses the entrant approving over HTTP (403), even a senior technician', function () {
    $r = enteredVia($this->w['senior']);

    $this->actingAs($this->w['senior'])->post(route('lab.results.approve', $r))->assertForbidden();
    $this->actingAs($this->w['senior'])->post(route('lab.results.return', $r), ['reason' => 'Self return attempt'])->assertForbidden();

    expect($r->fresh()->status)->toBe(LabResultStatus::Entered);
});

it('lets a second senior technician approve over HTTP', function () {
    $r = enteredVia($this->w['senior']);

    $this->actingAs($this->w['senior2'])->post(route('lab.results.approve', $r))->assertRedirect(route('lab.results.approval-queue'));

    expect($r->fresh()->status)->toBe(LabResultStatus::Approved)
        ->and($r->fresh()->approved_by)->toBe($this->w['senior2']->id);
});

it('ignores an approver id sent in the request body', function () {
    $r = enteredVia($this->w['tech']);

    $this->actingAs($this->w['senior'])->post(route('lab.results.approve', $r), [
        'approved_by' => $this->w['senior2']->id,
        'entered_by' => $this->w['senior2']->id,
    ])->assertRedirect();

    expect($r->fresh()->approved_by)->toBe($this->w['senior']->id)
        ->and($r->fresh()->entered_by)->toBe($this->w['tech']->id);
});

it('does not let a senior approve their own entry by claiming another entrant in the body', function () {
    $r = enteredVia($this->w['senior']);

    $this->actingAs($this->w['senior'])->post(route('lab.results.approve', $r), ['entered_by' => $this->w['tech']->id])->assertForbidden();
    expect($r->fresh()->status)->toBe(LabResultStatus::Entered);
});

it('refuses a duplicate approval with 409', function () {
    $r = enteredVia($this->w['tech']);
    $this->actingAs($this->w['senior'])->post(route('lab.results.approve', $r))->assertRedirect();

    $this->actingAs($this->w['senior2'])->postJson(route('lab.results.approve', $r))->assertStatus(409);
    expect($r->fresh()->approved_by)->toBe($this->w['senior']->id);
});

it('denies approval to a technician without the permission and to other roles', function (string $who) {
    $r = enteredVia($this->w['senior']);

    $this->actingAs($this->w[$who])->get(route('lab.results.approval-queue'))->assertForbidden();
    $this->actingAs($this->w[$who])->post(route('lab.results.approve', $r))->assertForbidden();
    $this->actingAs($this->w[$who])->post(route('lab.results.return', $r), ['reason' => 'Some reason'])->assertForbidden();
    expect($r->fresh()->status)->toBe(LabResultStatus::Entered);
})->with(['tech', 'doctor', 'nurse', 'reception', 'billing', 'pharmacist', 'admin']);

it('returns a result over HTTP only with a reason', function () {
    $r = enteredVia($this->w['tech']);

    $this->actingAs($this->w['senior'])->post(route('lab.results.return', $r), ['reason' => ''])->assertSessionHasErrors('reason');
    expect($r->fresh()->status)->toBe(LabResultStatus::Entered);

    $this->actingAs($this->w['senior'])->post(route('lab.results.return', $r), ['reason' => 'Haemolysed, please recollect'])->assertRedirect();
    expect($r->fresh()->status)->toBe(LabResultStatus::Returned)
        ->and($r->item->fresh()->status)->toBe(LabItemStatus::Received);
});

it('returns 404 approving another branch\'s result', function () {
    $foreign = LabResult::factory()->create(['branch_id' => foreignItem()->branch_id]);

    $this->actingAs($this->w['senior'])->post(route('lab.results.approve', $foreign))->assertNotFound();
});

/* ------------------------------- amend ------------------------------- */

it('amends over HTTP with a required reason', function () {
    $v1 = approvedVia();

    $this->actingAs($this->w['tech'])->post(route('lab.results.amend', $v1->item), ['value' => '15'])->assertSessionHasErrors('amend_reason');
    $this->actingAs($this->w['tech'])->post(route('lab.results.amend', $v1->item), ['value' => '15', 'amend_reason' => 'Transcription error'])
        ->assertRedirect(route('lab.results.show', $v1->item));

    expect(LabResult::query()->where('lab_order_item_id', $v1->lab_order_item_id)->count())->toBe(2);
    $this->actingAs($this->w['doctor'])->post(route('lab.results.amend', $v1->item), ['value' => '16', 'amend_reason' => 'Doctor attempt'])->assertForbidden();
});

/* ---------------------------- doctor access --------------------------- */

it('never shows entered or returned results to doctors (JSON)', function () {
    enteredVia($this->w['tech'], '11.1');
    $returned = enteredVia($this->w['tech'], '22.2');
    $this->actingAs($this->w['senior'])->post(route('lab.results.return', $returned), ['reason' => 'Please re-run'])->assertRedirect();

    $json = $this->actingAs($this->w['doctor'])->getJson(route('lab.results.for-encounter', $this->w['encounter']))
        ->assertOk()
        ->assertJsonPath('view', 'clinician')
        ->assertJsonCount(0, 'results')
        ->assertJsonPath('pending_count', 2)
        ->getContent();

    expect($json)->not->toContain('11.1')->not->toContain('22.2');
});

it('shows doctors the approved result with approver and flag', function () {
    $r = approvedVia('5');

    $this->actingAs($this->w['doctor'])->getJson(route('lab.results.for-encounter', $this->w['encounter']))
        ->assertOk()
        ->assertJsonCount(1, 'results')
        ->assertJsonPath('results.0.result.value', '5')
        ->assertJsonPath('results.0.result.flag', 'critical_low')
        ->assertJsonPath('results.0.result.critical', true)
        ->assertJsonPath('results.0.result.approved_by', $this->w['senior']->name)
        ->assertJsonPath('results.0.viewed', false)
        ->assertJsonMissingPath('results.0.versions');

    // Any doctor in the branch may read (contract: same branch + lab.results.view).
    $this->actingAs($this->w['otherDoctor'])->getJson(route('lab.results.for-encounter', $this->w['encounter']))->assertOk()->assertJsonCount(1, 'results');
    expect($r->item->fresh()->doctor_viewed_at)->toBeNull();
});

it('gives lab staff every version in the JSON', function () {
    $v1 = approvedVia();
    $this->actingAs($this->w['tech'])->post(route('lab.results.amend', $v1->item), ['value' => '15', 'amend_reason' => 'Transcription error']);

    $this->actingAs($this->w['tech'])->getJson(route('lab.results.for-encounter', $this->w['encounter']))
        ->assertOk()
        ->assertJsonPath('view', 'laboratory')
        ->assertJsonCount(2, 'results.0.versions')
        ->assertJsonPath('results.0.versions.0.status', 'entered')
        ->assertJsonPath('results.0.versions.1.approved_by', $this->w['senior']->name);
});

it('denies the results JSON and page to roles without lab.results.view', function (string $who) {
    $r = approvedVia();

    $this->actingAs($this->w[$who])->getJson(route('lab.results.for-encounter', $this->w['encounter']))->assertForbidden();
    $this->actingAs($this->w[$who])->get(route('lab.results.show', $r->item))->assertForbidden();
})->with(['nurse', 'reception', 'billing', 'pharmacist', 'admin']);

it('returns 404 for another branch\'s encounter', function () {
    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    Auth::forgetUser();
    $foreign = Encounter::factory()->create(['branch_id' => $other->id]);

    $this->actingAs($this->w['doctor'])->getJson(route('lab.results.for-encounter', $foreign))->assertNotFound();
});

it('shows the ordering doctor the approved result page, audits it and marks it viewed', function () {
    $r = approvedVia();

    $this->actingAs($this->w['doctor'])->get(route('lab.results.show', $r->item))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('hms/lab/ResultShow')
            ->where('view', 'clinician')
            ->where('item.result.value', '14.2')
            ->missing('item.versions')
            ->missing('amend_url'));

    $audit = AuditLog::query()->where('action', 'lab.result.viewed')->sole();
    expect($r->item->fresh()->doctor_viewed_at)->not->toBeNull()
        ->and($audit->user_id)->toBe($this->w['doctor']->id)
        ->and($audit->entity_id)->toBe((string) $r->id)
        ->and($audit->metadata['ordering_doctor'])->toBeTrue();
});

it('does not mark viewed when another doctor or a technician opens the page (still audited)', function () {
    $r = approvedVia();

    $this->actingAs($this->w['otherDoctor'])->get(route('lab.results.show', $r->item))->assertOk();
    $this->actingAs($this->w['tech'])->get(route('lab.results.show', $r->item))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('view', 'laboratory')->has('item.versions', 1)->where('amend_url', route('lab.results.amend', $r->item, false)));

    expect($r->item->fresh()->doctor_viewed_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'lab.result.viewed')->count())->toBe(2);
});

it('gives doctors a 404 page for an item whose result is not approved', function () {
    $entered = enteredVia($this->w['tech'], '11.1');

    $this->actingAs($this->w['doctor'])->get(route('lab.results.show', $entered->item))->assertNotFound();
    expect(AuditLog::query()->where('action', 'lab.result.viewed')->count())->toBe(0);

    $this->actingAs($this->w['senior'])->post(route('lab.results.return', $entered), ['reason' => 'Please re-run']);
    $this->actingAs($this->w['doctor'])->get(route('lab.results.show', $entered->item))->assertNotFound();
});

it('shows doctors the previous approved version on the page while a correction is pending', function () {
    $v1 = approvedVia('14.2');
    $this->actingAs($this->w['tech'])->post(route('lab.results.amend', $v1->item), ['value' => '9.9', 'amend_reason' => 'Transcription error']);

    $response = $this->actingAs($this->w['doctor'])->get(route('lab.results.show', $v1->item))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('item.result.version', 1)->where('item.correction_pending', true));

    expect($response->getContent())->not->toContain('9.9');
});

/* ------------------------------ dashboard ----------------------------- */

it('counts results ready for the ordering doctor until opened', function () {
    $r = approvedVia();
    enteredVia($this->w['tech']); // not approved: not counted

    $this->actingAs($this->w['doctor'])->get(route('dashboard.doctor'))
        ->assertInertia(fn (Assert $page) => $page->where('stats.results_ready', 1));
    $this->actingAs($this->w['otherDoctor'])->get(route('dashboard.doctor'))
        ->assertInertia(fn (Assert $page) => $page->where('stats.results_ready', 0));

    $this->actingAs($this->w['doctor'])->get(route('lab.results.show', $r->item))->assertOk();
    $this->actingAs($this->w['doctor'])->get(route('dashboard.doctor'))
        ->assertInertia(fn (Assert $page) => $page->where('stats.results_ready', 0));
});

it('treats a doctor who also holds lab roles as a clinician', function () {
    expect(ResultService::seesAllVersions($this->w['doctor']))->toBeFalse()
        ->and(ResultService::seesAllVersions($this->w['tech']))->toBeTrue()
        ->and(ResultService::seesAllVersions($this->w['senior']))->toBeTrue();

    $dual = User::factory()->withRoles('doctor', 'lab_technician')->inBranch($this->w['branch'])->create();
    expect(ResultService::seesAllVersions($dual))->toBeFalse();
});
