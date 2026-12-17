<?php

use App\Enums\LabFlag;
use App\Enums\LabItemStatus;
use App\Enums\LabResultStatus;
use App\Models\Branch;
use App\Models\Exceptions\ImmutableLabResultException;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Services\Lab\LabResultConflict;
use App\Services\Lab\ResultService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = labWorld();
    $this->svc = app(ResultService::class);
});

/** Enter as the plain technician and approve as the first senior; returns the approved v1. */
function approvedResult(string $value = '14.2'): LabResult
{
    $w = test()->w;
    $item = receivedItem();
    as_user($w['tech']);
    $r = test()->svc->enter($item, $w['tech'], $value);
    as_user($w['senior']);

    return test()->svc->approve($r, $w['senior']);
}

/* ------------------------------- enter ------------------------------- */

it('enters version 1 with the catalogue unit, range and a server-computed flag', function () {
    $item = receivedItem(labTest(['unit' => 'g/dL']));
    as_user($this->w['tech']);

    $r = $this->svc->enter($item, $this->w['tech'], ' 12.5 ', ' haemolysed slightly ');

    expect($r->version)->toBe(1)
        ->and($r->status)->toBe(LabResultStatus::Entered)
        ->and($r->value)->toBe('12.5')
        ->and($r->unit)->toBe('g/dL')
        ->and($r->ref_range)->toBe('13.00 - 17.00')
        ->and($r->flag)->toBe(LabFlag::Low)
        ->and($r->comment)->toBe('haemolysed slightly')
        ->and($r->entered_by)->toBe($this->w['tech']->id)
        ->and($item->fresh()->status)->toBe(LabItemStatus::Entered);
});

it('computes flags at the boundaries', function (string $value, LabFlag $flag) {
    $item = receivedItem(labTest(['ref_low' => '13.00', 'ref_high' => '17.00', 'critical_low' => '7.00', 'critical_high' => '20.00']));
    as_user($this->w['tech']);

    expect($this->svc->enter($item, $this->w['tech'], $value)->flag)->toBe($flag);
})->with([
    'well below critical' => ['3', LabFlag::CriticalLow],
    'at critical low' => ['7', LabFlag::CriticalLow],
    'just above critical low' => ['7.01', LabFlag::Low],
    'just below ref low' => ['12.99', LabFlag::Low],
    'at ref low' => ['13', LabFlag::Normal],
    'mid range' => ['15.0', LabFlag::Normal],
    'at ref high' => ['17.00', LabFlag::Normal],
    'just above ref high' => ['17.01', LabFlag::High],
    'just below critical high' => ['19.99', LabFlag::High],
    'at critical high' => ['20', LabFlag::CriticalHigh],
    'negative number' => ['-1', LabFlag::CriticalLow],
]);

it('flags non-numeric tests against ref_text', function (string $value, LabFlag $flag) {
    $item = receivedItem(labTest([
        'is_numeric' => false, 'unit' => null, 'ref_low' => null, 'ref_high' => null,
        'critical_low' => null, 'critical_high' => null, 'ref_text' => 'Negative',
    ]));
    as_user($this->w['tech']);

    $r = $this->svc->enter($item, $this->w['tech'], $value);

    expect($r->flag)->toBe($flag)->and($r->ref_range)->toBe('Negative');
})->with([
    'match' => ['Negative', LabFlag::Normal],
    'case and spaces' => ['  negative ', LabFlag::Normal],
    'different' => ['Positive (++)', LabFlag::Abnormal],
]);

it('rejects a non-numeric value for a numeric test', function (string $value) {
    $item = receivedItem();
    as_user($this->w['tech']);

    expect(fn () => $this->svc->enter($item, $this->w['tech'], $value))->toThrow(ValidationException::class);
    expect(LabResult::query()->count())->toBe(0)
        ->and($item->fresh()->status)->toBe(LabItemStatus::Received);
})->with(['abc', '12,5', '1e3', '', '  ', '<5', '12.34567']);

it('refuses entry when the item is not received', function (LabItemStatus $status) {
    $item = receivedItem();
    $item->forceFill(['status' => $status])->save();
    as_user($this->w['tech']);

    expect(fn () => $this->svc->enter($item, $this->w['tech'], '14'))->toThrow(LabResultConflict::class);
    expect(LabResult::query()->count())->toBe(0);
})->with([LabItemStatus::Ordered, LabItemStatus::Collected, LabItemStatus::Entered, LabItemStatus::Approved, LabItemStatus::Cancelled, LabItemStatus::Rejected]);

it('refuses entry without lab.results.enter', function (string $who) {
    $item = receivedItem();
    as_user($this->w[$who]);

    expect(fn () => $this->svc->enter($item, $this->w[$who], '14'))->toThrow(AuthorizationException::class);
})->with(['doctor', 'nurse', 'reception', 'billing', 'pharmacist', 'admin']);

it('refuses a second entry of the same item (stale model)', function () {
    $item = receivedItem();
    $stale = $item->fresh();
    as_user($this->w['tech']);
    $this->svc->enter($item, $this->w['tech'], '14');

    expect(fn () => $this->svc->enter($stale, $this->w['senior'], '15'))->toThrow(LabResultConflict::class);
    expect(LabResult::query()->count())->toBe(1);
});

/* ------------------------------ approve ------------------------------ */

it('lets a second senior technician approve', function () {
    $item = receivedItem();
    as_user($this->w['senior']);
    $r = $this->svc->enter($item, $this->w['senior'], '14');

    as_user($this->w['senior2']);
    $approved = $this->svc->approve($r, $this->w['senior2']);

    expect($approved->status)->toBe(LabResultStatus::Approved)
        ->and($approved->approved_by)->toBe($this->w['senior2']->id)
        ->and($approved->approved_at)->not->toBeNull()
        ->and($item->fresh()->status)->toBe(LabItemStatus::Approved);
});

it('never lets the entrant approve, even a senior technician', function () {
    $item = receivedItem();
    as_user($this->w['senior']);
    $r = $this->svc->enter($item, $this->w['senior'], '14');

    expect(fn () => $this->svc->approve($r, $this->w['senior']))->toThrow(AuthorizationException::class);
    expect($r->fresh()->status)->toBe(LabResultStatus::Entered)
        ->and($r->fresh()->approved_by)->toBeNull()
        ->and($item->fresh()->status)->toBe(LabItemStatus::Entered);
});

it('checks the STORED entrant, not the in-memory model', function () {
    $item = receivedItem();
    as_user($this->w['senior']);
    $r = $this->svc->enter($item, $this->w['senior'], '14');

    // A tampered instance claiming someone else entered it changes nothing: the locked row is re-read.
    $r->entered_by = $this->w['tech']->id;

    expect(fn () => $this->svc->approve($r, $this->w['senior']))->toThrow(AuthorizationException::class);
    expect($r->fresh()->status)->toBe(LabResultStatus::Entered);
});

it('refuses approval by a plain technician or a doctor', function (string $who) {
    $item = receivedItem();
    as_user($this->w['senior']);
    $r = $this->svc->enter($item, $this->w['senior'], '14');
    as_user($this->w[$who]);

    expect(fn () => $this->svc->approve($r, $this->w[$who]))->toThrow(AuthorizationException::class);
    expect($r->fresh()->status)->toBe(LabResultStatus::Entered);
})->with(['tech', 'doctor', 'admin', 'nurse']);

it('refuses a duplicate approval (double click / race with a stale model)', function () {
    $item = receivedItem();
    as_user($this->w['tech']);
    $r = $this->svc->enter($item, $this->w['tech'], '14');
    $stale = $r->fresh();

    as_user($this->w['senior']);
    $this->svc->approve($r, $this->w['senior']);

    as_user($this->w['senior2']);
    expect(fn () => $this->svc->approve($stale, $this->w['senior2']))->toThrow(LabResultConflict::class);
    expect($r->fresh()->approved_by)->toBe($this->w['senior']->id)
        ->and(LabResult::query()->where('status', 'approved')->count())->toBe(1);
});

it('refuses approving a returned result', function () {
    $item = receivedItem();
    as_user($this->w['tech']);
    $r = $this->svc->enter($item, $this->w['tech'], '14');
    as_user($this->w['senior']);
    $this->svc->return($r, $this->w['senior'], 'Please re-run the sample');

    expect(fn () => $this->svc->approve($r, $this->w['senior2']))->toThrow(LabResultConflict::class);
});

/* ------------------------------- return ------------------------------ */

it('returns an entry with a reason and puts the item back to received', function () {
    $item = receivedItem();
    as_user($this->w['tech']);
    $r = $this->svc->enter($item, $this->w['tech'], '14');

    as_user($this->w['senior']);
    $returned = $this->svc->return($r, $this->w['senior'], '  Value implausible, re-run  ');

    expect($returned->status)->toBe(LabResultStatus::Returned)
        ->and($returned->return_reason)->toBe('Value implausible, re-run')
        ->and($returned->returned_by)->toBe($this->w['senior']->id)
        ->and($item->fresh()->status)->toBe(LabItemStatus::Received);

    // Re-entry adds version 2; version 1 stays as history.
    as_user($this->w['tech']);
    $v2 = $this->svc->enter($item->fresh(), $this->w['tech'], '14.5');
    expect($v2->version)->toBe(2)->and($r->fresh()->status)->toBe(LabResultStatus::Returned);
});

it('requires a reason to return', function (string $reason) {
    $item = receivedItem();
    as_user($this->w['tech']);
    $r = $this->svc->enter($item, $this->w['tech'], '14');
    as_user($this->w['senior']);

    expect(fn () => $this->svc->return($r, $this->w['senior'], $reason))->toThrow(ValidationException::class);
    expect($r->fresh()->status)->toBe(LabResultStatus::Entered);
})->with(['', '   ', 'abc']);

it('does not let the entrant return their own entry', function () {
    $item = receivedItem();
    as_user($this->w['senior']);
    $r = $this->svc->enter($item, $this->w['senior'], '14');

    expect(fn () => $this->svc->return($r, $this->w['senior'], 'Changing my mind'))->toThrow(AuthorizationException::class);
    expect($r->fresh()->status)->toBe(LabResultStatus::Entered);
});

/* ------------------------------- amend ------------------------------- */

it('amends by adding version 2; clinicians keep seeing version 1 until it is approved', function () {
    $v1 = approvedResult('14.2');
    $item = $v1->item->fresh();
    $encounter = $this->w['encounter'];

    as_user($this->w['tech']);
    $v2 = $this->svc->amend($item, $this->w['tech'], '9.1', null, 'Transcription error on v1');

    expect($v2->version)->toBe(2)
        ->and($v2->status)->toBe(LabResultStatus::Entered)
        ->and($v2->amend_reason)->toBe('Transcription error on v1')
        ->and($v2->flag)->toBe(LabFlag::Low)
        ->and($item->fresh()->status)->toBe(LabItemStatus::Entered)
        ->and($v1->fresh()->status)->toBe(LabResultStatus::Approved);

    as_user($this->w['doctor']);
    $seen = $this->svc->forEncounter($encounter, $this->w['doctor']);
    expect($seen['view'])->toBe('clinician')
        ->and($seen['results'])->toHaveCount(1)
        ->and($seen['results'][0]['result']['version'])->toBe(1)
        ->and($seen['results'][0]['result']['value'])->toBe('14.2')
        ->and($seen['results'][0]['correction_pending'])->toBeTrue()
        ->and(json_encode($seen))->not->toContain('9.1');

    // The amender cannot approve their own correction; a senior who did not enter it can.
    as_user($this->w['tech']);
    expect(fn () => $this->svc->approve($v2, $this->w['tech']))->toThrow(AuthorizationException::class);
    as_user($this->w['senior2']);
    $this->svc->approve($v2, $this->w['senior2']);

    expect($v1->fresh()->status)->toBe(LabResultStatus::Superseded)
        ->and($v2->fresh()->status)->toBe(LabResultStatus::Approved)
        ->and($item->fresh()->status)->toBe(LabItemStatus::Approved);

    as_user($this->w['doctor']);
    $seen = $this->svc->forEncounter($encounter, $this->w['doctor']);
    expect($seen['results'][0]['result']['version'])->toBe(2)
        ->and($seen['results'][0]['result']['value'])->toBe('9.1')
        ->and($seen['results'][0]['result']['amended'])->toBeTrue()
        ->and(json_encode($seen))->not->toContain('14.2');
});

it('resets the doctor viewed mark when a correction is approved', function () {
    $v1 = approvedResult();
    $item = $v1->item;
    $item->forceFill(['doctor_viewed_at' => now()])->save();

    as_user($this->w['tech']);
    $v2 = $this->svc->amend($item->fresh(), $this->w['tech'], '15', null, 'Recalibrated analyser');
    as_user($this->w['senior2']);
    $this->svc->approve($v2, $this->w['senior2']);

    expect($item->fresh()->doctor_viewed_at)->toBeNull();
});

it('keeps the item approved when a correction is returned', function () {
    $v1 = approvedResult();
    as_user($this->w['tech']);
    $v2 = $this->svc->amend($v1->item->fresh(), $this->w['tech'], '15', null, 'Recalibrated analyser');
    as_user($this->w['senior2']);
    $this->svc->return($v2, $this->w['senior2'], 'Correction not justified');

    expect($v1->fresh()->status)->toBe(LabResultStatus::Approved)
        ->and($v1->item->fresh()->status)->toBe(LabItemStatus::Approved);
});

it('requires an amend reason, an approved item and the enter permission', function () {
    $v1 = approvedResult();
    $item = $v1->item->fresh();

    as_user($this->w['tech']);
    expect(fn () => $this->svc->amend($item, $this->w['tech'], '15', null, ' '))->toThrow(ValidationException::class);
    as_user($this->w['doctor']);
    expect(fn () => $this->svc->amend($item, $this->w['doctor'], '15', null, 'Valid reason'))->toThrow(AuthorizationException::class);

    as_user($this->w['tech']);
    $this->svc->amend($item, $this->w['tech'], '15', null, 'Valid reason');
    // A second correction while one is pending is refused.
    expect(fn () => $this->svc->amend($item->fresh(), $this->w['tech'], '16', null, 'Another reason'))->toThrow(LabResultConflict::class);

    $pending = receivedItem();
    expect(fn () => $this->svc->amend($pending, $this->w['tech'], '16', null, 'Not approved yet'))->toThrow(LabResultConflict::class);
    expect(LabResult::query()->count())->toBe(2);
});

/* ---------------------------- immutability --------------------------- */

it('blocks updates to an approved row through Eloquent', function (array $change) {
    $r = approvedResult()->fresh();

    expect(fn () => $r->update($change))->toThrow(ImmutableLabResultException::class);
    expect($r->fresh()->status)->toBe(LabResultStatus::Approved)->and($r->fresh()->value)->toBe('14.2');
})->with([
    'value' => [['value' => '99']],
    'flag' => [['flag' => LabFlag::Normal->value, 'value' => '1']],
    'approver' => [['approved_by' => null]],
    'back to entered' => [['status' => LabResultStatus::Entered->value]],
    'superseded with no newer version' => [['status' => LabResultStatus::Superseded->value]],
    'superseded plus value change' => [['status' => LabResultStatus::Superseded->value, 'value' => '1']],
]);

it('blocks deleting any lab result', function () {
    $approved = approvedResult();
    $item = receivedItem();
    as_user($this->w['tech']);
    $entered = $this->svc->enter($item, $this->w['tech'], '14');

    expect(fn () => $approved->delete())->toThrow(ImmutableLabResultException::class);
    expect(fn () => $entered->delete())->toThrow(ImmutableLabResultException::class);
    expect(LabResult::query()->count())->toBe(2);
});

it('freezes superseded and returned rows', function () {
    $v1 = approvedResult();
    as_user($this->w['tech']);
    $v2 = $this->svc->amend($v1->item->fresh(), $this->w['tech'], '15', null, 'Recalibrated analyser');
    as_user($this->w['senior2']);
    $this->svc->approve($v2, $this->w['senior2']);

    $superseded = $v1->fresh();
    expect(fn () => $superseded->update(['status' => LabResultStatus::Approved->value]))->toThrow(ImmutableLabResultException::class);

    $item = receivedItem();
    as_user($this->w['tech']);
    $r = $this->svc->enter($item, $this->w['tech'], '14');
    as_user($this->w['senior']);
    $returned = $this->svc->return($r, $this->w['senior'], 'Please re-run');
    expect(fn () => $returned->fresh()->update(['return_reason' => 'edited']))->toThrow(ImmutableLabResultException::class);
});

it('blocks changing the value of an entered row and self-approval at the model layer', function () {
    $item = receivedItem();
    as_user($this->w['tech']);
    $r = $this->svc->enter($item, $this->w['tech'], '14')->fresh();

    expect(fn () => $r->update(['value' => '15']))->toThrow(ImmutableLabResultException::class);
    expect(fn () => $r->fresh()->update(['status' => 'approved', 'approved_by' => $this->w['tech']->id, 'approved_at' => now()]))
        ->toThrow(ImmutableLabResultException::class);
    expect(fn () => LabResult::factory()->create(['status' => 'approved', 'entered_by' => $this->w['tech']->id, 'approved_by' => $this->w['tech']->id, 'approved_at' => now()]))
        ->toThrow(ImmutableLabResultException::class);
});

it('re-checks the branch on the stored row, not the caller\'s model', function () {
    $other = Branch::query()->create(['code' => 'BR2', 'name' => 'Second', 'is_active' => true]);
    Auth::forgetUser(); // CLI context: no branch scope at all
    $foreign = LabOrderItem::factory()->status(LabItemStatus::Received)->create(['branch_id' => $other->id]);
    $foreign->branch_id = $this->w['branch']->id; // tampered in memory

    expect(fn () => $this->svc->enter($foreign, $this->w['tech'], '14'))->toThrow(AuthorizationException::class);
    expect(LabResult::acrossBranches()->count())->toBe(0);
});
