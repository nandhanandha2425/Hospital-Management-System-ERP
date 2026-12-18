<?php

use App\Enums\InvoiceStatus;
use App\Enums\RefundStatus;
use App\Models\Refund;
use App\Services\Billing\RefundAmounts;
use App\Services\Billing\RefundConflict;
use App\Services\Billing\RefundService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = refundWorld();
    $this->svc = app(RefundService::class);
    $this->invoice = refundInvoice(50000);
    $this->payment = refundPayment($this->invoice, 50000);
});

function requestAs($user, $payment, int $amount = 10000, string $reason = 'Synthetic duplicate charge'): Refund
{
    return test()->svc->request($payment, refundActor($user), $amount, $reason);
}

/* --------------------------- segregation of duties --------------------------- */

it('never lets the requester approve or reject their own refund, even holding both permissions', function () {
    $refund = requestAs($this->w['both'], $this->payment);

    expect(fn () => $this->svc->approve($refund, $this->w['both'], 'cash'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->svc->reject($refund, $this->w['both'], 'Not my own call'))->toThrow(AuthorizationException::class)
        ->and($refund->fresh()->status)->toBe(RefundStatus::Requested);
});

it('checks the STORED requester, not the in-memory model the caller passes', function () {
    $refund = requestAs($this->w['both'], $this->payment);

    // A tampered in-memory copy claiming someone else requested it changes nothing.
    $tampered = $refund->replicate();
    $tampered->id = $refund->id;
    $tampered->requested_by = $this->w['billing']->id;

    expect(fn () => $this->svc->approve($tampered, $this->w['both'], 'cash'))->toThrow(AuthorizationException::class)
        ->and($refund->fresh()->status)->toBe(RefundStatus::Requested);
});

it('lets an admin approve a billing request and records method, decider and time', function () {
    $refund = requestAs($this->w['billing'], $this->payment, 12345);

    $approved = $this->svc->approve($refund, refundActor($this->w['admin']), 'upi', 'Returned via UPI');

    expect($approved->status)->toBe(RefundStatus::Approved)
        ->and($approved->refund_method)->toBe('upi')
        ->and($approved->decided_by)->toBe($this->w['admin']->id)
        ->and($approved->decided_at)->not->toBeNull()
        ->and($approved->requested_by)->toBe($this->w['billing']->id)
        ->and($approved->amount_paise)->toBe(12345);
});

it('lets a user holding both permissions approve someone ELSE\'s request', function () {
    $refund = requestAs($this->w['billing'], $this->payment);

    expect($this->svc->approve($refund, refundActor($this->w['both']), 'cash')->status)->toBe(RefundStatus::Approved);
});

it('refuses deciders without billing.refunds.approve', function (string $who) {
    $refund = requestAs($this->w['billing'], $this->payment);

    expect(fn () => $this->svc->approve($refund, refundActor($this->w[$who]), 'cash'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->svc->reject($refund, $this->w[$who], 'Synthetic note'))->toThrow(AuthorizationException::class);
})->with(['billing2', 'doctor', 'nurse', 'lab', 'pharmacist', 'receptionist']);

it('refuses requesters without billing.refunds.request', function (string $who) {
    expect(fn () => requestAs($this->w[$who], $this->payment))->toThrow(AuthorizationException::class);
    expect(Refund::query()->count())->toBe(0);
})->with(['admin', 'doctor', 'nurse', 'lab', 'pharmacist', 'receptionist']);

/* --------------------------------- state --------------------------------- */

it('refuses to decide a refund twice (409 conflict)', function () {
    $refund = requestAs($this->w['billing'], $this->payment);
    $this->svc->approve($refund, refundActor($this->w['admin']), 'cash');

    expect(fn () => $this->svc->approve($refund, $this->w['admin2'], 'cash'))->toThrow(RefundConflict::class)
        ->and(fn () => $this->svc->reject($refund, $this->w['admin2'], 'Too late now'))->toThrow(RefundConflict::class);

    $rejected = requestAs($this->w['billing'], $this->payment);
    $this->svc->reject($rejected, refundActor($this->w['admin']), 'Duplicate request');

    expect(fn () => $this->svc->approve($rejected, $this->w['admin2'], 'cash'))->toThrow(RefundConflict::class);
});

it('requires a note of at least 5 characters to reject', function (string $note) {
    $refund = requestAs($this->w['billing'], $this->payment);

    expect(fn () => $this->svc->reject($refund, refundActor($this->w['admin']), $note))->toThrow(ValidationException::class)
        ->and($refund->fresh()->status)->toBe(RefundStatus::Requested);
})->with(['', '    ', 'no']);

it('requires a valid refund method to approve', function () {
    $refund = requestAs($this->w['billing'], $this->payment);

    expect(fn () => $this->svc->approve($refund, refundActor($this->w['admin']), 'cheque'))->toThrow(ValidationException::class);
});

/* --------------------------------- amounts --------------------------------- */

it('refuses zero, negative or more than the payment', function (int $amount) {
    expect(fn () => requestAs($this->w['billing'], $this->payment, $amount))->toThrow(ValidationException::class);
})->with([0, -100, 50001]);

it('reserves requested amounts: two requests together may not exceed the payment', function () {
    requestAs($this->w['billing'], $this->payment, 30000);

    expect(fn () => requestAs($this->w['billing2'], $this->payment, 20001))->toThrow(ValidationException::class);
    expect(requestAs($this->w['billing2'], $this->payment, 20000)->amount_paise)->toBe(20000)
        ->and(RefundAmounts::forPayment($this->payment)['refundable'])->toBe(0);
});

it('counts approved refunds and releases rejected ones', function () {
    $a = requestAs($this->w['billing'], $this->payment, 20000);
    $b = requestAs($this->w['billing'], $this->payment, 30000);
    $this->svc->approve($a, refundActor($this->w['admin']), 'cash');
    $this->svc->reject($b, $this->w['admin'], 'Patient changed mind');

    expect(RefundAmounts::forPayment($this->payment))->toBe(['approved' => 20000, 'requested' => 0, 'refundable' => 30000]);
    expect(fn () => requestAs($this->w['billing'], $this->payment, 30001))->toThrow(ValidationException::class);
    expect(requestAs($this->w['billing'], $this->payment, 30000)->status)->toBe(RefundStatus::Requested);
});

it('is per payment: another payment on the same invoice has its own limit', function () {
    $invoice = refundInvoice(80000);
    $p1 = refundPayment($invoice, 50000);
    $p2 = refundPayment($invoice, 30000);
    requestAs($this->w['billing'], $p1, 50000);

    expect(fn () => requestAs($this->w['billing'], $p2, 30001))->toThrow(ValidationException::class)
        ->and(requestAs($this->w['billing'], $p2, 30000)->payment_id)->toBe($p2->id);
});

it('never approves more than the payment even if a raw write slipped past request()', function () {
    $refund = requestAs($this->w['billing'], $this->payment, 40000);
    // Simulate a corrupt history: a second "requested" row inserted with the query builder.
    DB::table('refunds')->insert([
        'branch_id' => $this->payment->branch_id, 'invoice_id' => $this->invoice->id, 'payment_id' => $this->payment->id,
        'amount_paise' => 40000, 'reason' => 'Raw insert', 'status' => 'approved', 'requested_by' => $this->w['billing2']->id,
        'requested_at' => now(), 'decided_by' => $this->w['admin2']->id, 'decided_at' => now(), 'refund_method' => 'cash',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => $this->svc->approve($refund, refundActor($this->w['admin']), 'cash'))->toThrow(RefundConflict::class)
        ->and($refund->fresh()->status)->toBe(RefundStatus::Requested);
});

/* --------------------------------- invoice state --------------------------------- */

it('refuses refunds on a draft or cancelled invoice', function (InvoiceStatus $status) {
    $invoice = refundInvoice(50000, $status);
    $payment = refundPayment($invoice, 10000);

    expect(fn () => requestAs($this->w['billing'], $payment, 5000))->toThrow(RefundConflict::class);
    expect(Refund::query()->count())->toBe(0);
})->with([InvoiceStatus::Draft, InvoiceStatus::Cancelled]);

/* --------------------------------- branches --------------------------------- */

it('refuses a payment from another branch', function () {
    $foreign = refundForeignPayment();

    expect(fn () => requestAs($this->w['billing'], $foreign, 1000))->toThrow(AuthorizationException::class);
});

it('reports canDecide only for a different approver on a requested refund', function () {
    $refund = requestAs($this->w['both'], $this->payment);

    expect(RefundService::canDecide($this->w['both'], $refund))->toBeFalse()
        ->and(RefundService::canDecide($this->w['admin'], $refund))->toBeTrue()
        ->and(RefundService::canDecide($this->w['billing'], $refund))->toBeFalse();

    $this->svc->approve($refund, refundActor($this->w['admin']), 'cash');
    expect(RefundService::canDecide($this->w['admin2'], $refund->fresh()))->toBeFalse();
});
