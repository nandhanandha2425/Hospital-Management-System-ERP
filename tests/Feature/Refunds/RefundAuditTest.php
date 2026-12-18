<?php

use App\Models\AuditLog;
use App\Models\Refund;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = refundWorld();
    $this->invoice = refundInvoice(50000);
    $this->payment = refundPayment($this->invoice, 50000);

    $this->logged = [];
    Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = $e->message.' '.json_encode($e->context));
});

/** Every audit row's metadata, decoded. */
function auditMeta(string $action): array
{
    $row = AuditLog::query()->where('action', $action)->latest('id')->firstOrFail();

    return [$row, is_array($row->metadata) ? $row->metadata : json_decode((string) $row->metadata, true)];
}

it('audits request, approval and rejection with requester and decider ids and no patient data', function () {
    $id = $this->actingAs($this->w['billing'])->postJson(route('billing.refunds.store', $this->payment), [
        'amount_paise' => 15000, 'reason' => 'Synthetic duplicate charge',
    ])->assertCreated()->json('id');
    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.approve', $id), ['refund_method' => 'upi'])->assertOk();

    $second = $this->actingAs($this->w['billing2'])->postJson(route('billing.refunds.store', $this->payment), [
        'amount_paise' => 5000, 'reason' => 'Synthetic second request',
    ])->assertCreated()->json('id');
    $this->actingAs($this->w['admin2'])->postJson(route('billing.refunds.reject', $second), ['decision_note' => 'Duplicate request'])->assertOk();

    [$requested, $meta] = auditMeta('billing.refund.requested');
    expect($requested->user_id)->toBe($this->w['billing2']->id)
        ->and($requested->entity_type)->toBe((new Refund)->getMorphClass())
        ->and($meta)->toMatchArray(['payment_id' => $this->payment->id, 'amount_paise' => 5000, 'requested_by' => $this->w['billing2']->id]);

    [$approved, $meta] = auditMeta('billing.refund.approved');
    expect($approved->user_id)->toBe($this->w['admin']->id)
        ->and((string) $approved->entity_id)->toBe((string) $id)
        ->and($meta)->toMatchArray([
            'requested_by' => $this->w['billing']->id,
            'decided_by' => $this->w['admin']->id,
            'amount_paise' => 15000,
            'refund_method' => 'upi',
        ]);

    [$rejected, $meta] = auditMeta('billing.refund.rejected');
    expect($rejected->reason)->toBe('Duplicate request')
        ->and($meta)->toMatchArray(['requested_by' => $this->w['billing2']->id, 'decided_by' => $this->w['admin2']->id]);

    // No patient name, UHID or mobile anywhere in the refund audit rows or the application log.
    $patient = $this->w['patient'];
    $rows = AuditLog::query()->where('action', 'like', 'billing.refund.%')->get();
    expect($rows)->toHaveCount(4);
    foreach ($rows as $row) {
        $text = json_encode($row->metadata).' '.$row->reason;
        expect($text)->not->toContain($patient->name)->not->toContain($patient->uhid);
    }
    foreach ($this->logged as $line) {
        expect($line)->not->toContain($patient->name)->not->toContain($patient->uhid);
    }

    $this->artisan('audit:verify')->assertSuccessful();
});

it('writes no audit row for a refused self-approval or a refused over-refund', function () {
    $id = $this->actingAs($this->w['both'])->postJson(route('billing.refunds.store', $this->payment), [
        'amount_paise' => 50000, 'reason' => 'Synthetic full refund',
    ])->assertCreated()->json('id');

    $this->actingAs($this->w['both'])->postJson(route('billing.refunds.approve', $id), ['refund_method' => 'cash'])->assertForbidden();
    $this->actingAs($this->w['billing'])->postJson(route('billing.refunds.store', $this->payment), [
        'amount_paise' => 1, 'reason' => 'Synthetic extra',
    ])->assertUnprocessable();

    expect(AuditLog::query()->where('action', 'billing.refund.approved')->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'billing.refund.requested')->count())->toBe(1);
    $this->artisan('audit:verify')->assertSuccessful();
});
