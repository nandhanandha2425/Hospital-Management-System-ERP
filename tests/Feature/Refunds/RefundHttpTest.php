<?php

use App\Enums\InvoiceStatus;
use App\Enums\RefundStatus;
use App\Models\AuditLog;
use App\Models\Refund;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = refundWorld();
    $this->invoice = refundInvoice(50000);
    $this->payment = refundPayment($this->invoice, 50000);
});

function postRefund($user, $payment, array $body = []): TestResponse
{
    return test()->actingAs($user)->postJson(route('billing.refunds.store', $payment), [
        'amount_paise' => 10000,
        'reason' => 'Synthetic overcharge',
        ...$body,
    ]);
}

function requestedVia($user = null, int $amount = 10000): Refund
{
    $user ??= test()->w['billing'];
    $id = postRefund($user, test()->payment, ['amount_paise' => $amount])->assertCreated()->json('id');
    Auth::forgetUser();

    return Refund::acrossBranches()->findOrFail($id);
}

/* --------------------------------- request --------------------------------- */

it('lets billing request a refund and ignores requested_by, status and decider fields in the body', function () {
    $response = postRefund($this->w['billing'], $this->payment, [
        'requested_by' => $this->w['admin']->id,
        'decided_by' => $this->w['admin']->id,
        'status' => 'approved',
        'refund_method' => 'cash',
        'invoice_id' => 999,
        'branch_id' => 999,
    ])->assertCreated();

    $refund = Refund::query()->findOrFail($response->json('id'));
    expect($refund->status)->toBe(RefundStatus::Requested)
        ->and($refund->requested_by)->toBe($this->w['billing']->id)
        ->and($refund->decided_by)->toBeNull()
        ->and($refund->refund_method)->toBeNull()
        ->and($refund->invoice_id)->toBe($this->invoice->id)
        ->and($refund->branch_id)->toBe($this->w['branch']->id);
});

it('validates amount and a reason of at least 5 characters', function (array $body, string $field) {
    postRefund($this->w['billing'], $this->payment, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'no reason' => [['reason' => ''], 'reason'],
    'short reason' => [['reason' => 'abc'], 'reason'],
    'zero' => [['amount_paise' => 0], 'amount_paise'],
    'decimal rupees' => [['amount_paise' => '100.50'], 'amount_paise'],
    'above payment' => [['amount_paise' => 50001], 'amount_paise'],
]);

it('refuses the second of two requests that together exceed the payment', function () {
    postRefund($this->w['billing'], $this->payment, ['amount_paise' => 40000])->assertCreated();
    postRefund($this->w['billing2'], $this->payment, ['amount_paise' => 10001])->assertUnprocessable()->assertJsonValidationErrors('amount_paise');

    expect(Refund::query()->count())->toBe(1);
});

it('refuses refunds on a draft or cancelled invoice with 409', function (InvoiceStatus $status) {
    $payment = refundPayment(refundInvoice(50000, $status), 10000);

    postRefund($this->w['billing'], $payment, ['amount_paise' => 1000])->assertStatus(409);
    expect(Refund::query()->count())->toBe(0);
})->with([InvoiceStatus::Draft, InvoiceStatus::Cancelled]);

it('denies requesting to roles without billing.refunds.request', function (string $who) {
    postRefund($this->w[$who], $this->payment)->assertForbidden();
    expect(Refund::query()->count())->toBe(0);
})->with(['admin', 'doctor', 'nurse', 'lab', 'pharmacist', 'receptionist']);

it('returns 404 for a payment in another branch', function () {
    $foreign = refundForeignPayment();

    postRefund($this->w['billing'], $foreign, ['amount_paise' => 1000])->assertNotFound();
});

/* ------------------------------ approve / reject ------------------------------ */

it('forbids the requester from approving or rejecting their own refund, whatever roles they hold', function () {
    $refund = requestedVia($this->w['both']);

    $this->actingAs($this->w['both'])->postJson(route('billing.refunds.approve', $refund), ['refund_method' => 'cash'])->assertForbidden();
    $this->actingAs($this->w['both'])->postJson(route('billing.refunds.reject', $refund), ['decision_note' => 'Rejecting own'])->assertForbidden();

    expect($refund->fresh()->status)->toBe(RefundStatus::Requested);
});

it('lets an admin approve a billing request; body fields cannot change who requested or decided', function () {
    $refund = requestedVia();

    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.approve', $refund), [
        'refund_method' => 'card',
        'decision_note' => 'Card reversal done',
        'decided_by' => $this->w['admin2']->id,
        'requested_by' => $this->w['admin']->id,
        'amount_paise' => 1,
    ])->assertOk()->assertJson(['status' => 'approved']);

    $refund->refresh();
    expect($refund->status)->toBe(RefundStatus::Approved)
        ->and($refund->decided_by)->toBe($this->w['admin']->id)
        ->and($refund->requested_by)->toBe($this->w['billing']->id)
        ->and($refund->amount_paise)->toBe(10000)
        ->and($refund->refund_method)->toBe('card');
});

it('does not let a requester pass themselves off as someone else via requested_by', function () {
    // The "both" user requests while claiming the admin requested it, then tries to approve.
    $id = postRefund($this->w['both'], $this->payment, ['requested_by' => $this->w['admin']->id])->assertCreated()->json('id');
    $refund = Refund::query()->findOrFail($id);

    $this->actingAs($this->w['both'])->postJson(route('billing.refunds.approve', $refund), ['refund_method' => 'cash'])->assertForbidden();
    expect($refund->fresh()->status)->toBe(RefundStatus::Requested);
});

it('denies approve and reject to users without billing.refunds.approve', function (string $who) {
    $refund = requestedVia();

    $this->actingAs($this->w[$who])->postJson(route('billing.refunds.approve', $refund), ['refund_method' => 'cash'])->assertForbidden();
    $this->actingAs($this->w[$who])->postJson(route('billing.refunds.reject', $refund), ['decision_note' => 'Synthetic note'])->assertForbidden();

    expect($refund->fresh()->status)->toBe(RefundStatus::Requested);
})->with(['billing2', 'doctor', 'nurse', 'lab', 'pharmacist', 'receptionist']);

it('returns 409 for a double approve and for approve after reject', function () {
    $refund = requestedVia();
    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.approve', $refund), ['refund_method' => 'cash'])->assertOk();
    $this->actingAs($this->w['admin2'])->postJson(route('billing.refunds.approve', $refund), ['refund_method' => 'cash'])->assertStatus(409);
    $this->actingAs($this->w['admin2'])->postJson(route('billing.refunds.reject', $refund), ['decision_note' => 'Second thoughts'])->assertStatus(409);

    $rejected = requestedVia();
    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.reject', $rejected), ['decision_note' => 'Duplicate request'])->assertOk();
    $this->actingAs($this->w['admin2'])->postJson(route('billing.refunds.approve', $rejected), ['refund_method' => 'cash'])->assertStatus(409);

    expect($rejected->fresh()->status)->toBe(RefundStatus::Rejected);
});

it('sends Inertia callers back with a conflict error instead of a 409 page', function () {
    $refund = requestedVia();
    $this->actingAs($this->w['admin'])->post(route('billing.refunds.approve', $refund), ['refund_method' => 'cash'])->assertRedirect();
    $this->actingAs($this->w['admin2'])->from(route('billing.refunds.index'))
        ->post(route('billing.refunds.approve', $refund), ['refund_method' => 'cash'])
        ->assertRedirect(route('billing.refunds.index'))
        ->assertSessionHasErrors('conflict');
});

it('requires a note to reject and a method to approve', function () {
    $refund = requestedVia();

    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.reject', $refund), [])->assertUnprocessable()->assertJsonValidationErrors('decision_note');
    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.reject', $refund), ['decision_note' => 'no'])->assertUnprocessable();
    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.approve', $refund), [])->assertUnprocessable()->assertJsonValidationErrors('refund_method');
    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.approve', $refund), ['refund_method' => 'cheque'])->assertUnprocessable();

    expect($refund->fresh()->status)->toBe(RefundStatus::Requested);
});

it('returns 404 when deciding a refund from another branch', function () {
    $foreign = refundForeignPayment();
    Auth::forgetUser();
    $other = Refund::factory()->create(['branch_id' => $foreign->branch_id, 'payment_id' => $foreign->id, 'amount_paise' => 1000]);

    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.approve', $other), ['refund_method' => 'cash'])->assertNotFound();
    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.reject', $other), ['decision_note' => 'Not ours here'])->assertNotFound();
});

/* --------------------------------- reading --------------------------------- */

it('shows billing only its own requests and admin all of them, with decide flags', function () {
    $mine = requestedVia($this->w['billing']);
    $theirs = requestedVia($this->w['billing2']);

    $this->actingAs($this->w['billing'])->get(route('billing.refunds.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('hms/billing/RefundList')
            ->where('sees_all', false)
            ->has('refunds', 1)
            ->where('refunds.0.id', (string) $mine->id)
            ->where('refunds.0.can_decide', false)
            ->where('refunds.0.approve_url', null));

    $this->actingAs($this->w['admin'])->get(route('billing.refunds.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('hms/billing/RefundList')
            ->where('sees_all', true)
            ->where('counts.requested', 2)
            ->has('refunds', 2)
            ->where('refunds.0.id', (string) $theirs->id)
            ->where('refunds.0.can_decide', true)
            ->where('refunds.0.approve_url', route('billing.refunds.approve', $theirs, false))
            ->missing('refunds.0.patient.phone')
            ->missing('refunds.0.patient.mobile'));

    // The "both" user sees all, but cannot decide a request of their own.
    $own = requestedVia($this->w['both']);
    $this->actingAs($this->w['both'])->get(route('billing.refunds.index'))
        ->assertInertia(fn (Assert $page) => $page->where('refunds.0.id', (string) $own->id)
            ->where('refunds.0.requested_by_me', true)
            ->where('refunds.0.can_decide', false));
});

it('filters the list by status and audits the view', function () {
    $refund = requestedVia();
    $this->actingAs($this->w['admin'])->postJson(route('billing.refunds.approve', $refund), ['refund_method' => 'cash']);
    requestedVia();

    $this->actingAs($this->w['admin'])->get(route('billing.refunds.index', ['status' => 'approved']))
        ->assertInertia(fn (Assert $page) => $page->where('status', 'approved')->has('refunds', 1)->where('refunds.0.decided_by', $this->w['admin']->name));
    $this->actingAs($this->w['admin'])->get(route('billing.refunds.index', ['status' => 'nonsense']))
        ->assertInertia(fn (Assert $page) => $page->where('status', 'requested'));

    expect(AuditLog::query()->where('action', 'billing.refund.viewed')->count())->toBe(2);
});

it('denies the list to roles without refund permissions', function (string $who) {
    $this->actingAs($this->w[$who])->get(route('billing.refunds.index'))->assertForbidden();
})->with(['doctor', 'nurse', 'lab', 'pharmacist', 'receptionist']);

it('serves the invoice panel JSON with refundable amounts and server-decided actions', function () {
    $refund = requestedVia($this->w['billing'], 15000);

    $this->actingAs($this->w['billing'])->getJson(route('billing.refunds.for-invoice', $this->invoice))
        ->assertOk()
        ->assertJsonPath('invoice.accepts_refunds', true)
        ->assertJsonPath('payments.0.refundable_paise', 35000)
        ->assertJsonPath('payments.0.requested_refunds_paise', 15000)
        ->assertJsonPath('payments.0.can_request', true)
        ->assertJsonPath('refunds.0.id', (string) $refund->id)
        ->assertJsonPath('refunds.0.status', 'requested')
        ->assertJsonPath('refunds.0.requested_by', $this->w['billing']->name)
        ->assertJsonPath('refunds.0.can_decide', false);

    $this->actingAs($this->w['admin'])->getJson(route('billing.refunds.for-invoice', $this->invoice))
        ->assertOk()
        ->assertJsonPath('payments.0.can_request', false)
        ->assertJsonPath('refunds.0.can_decide', true);

    expect(AuditLog::query()->where('action', 'billing.refund.viewed')->where('entity_id', (string) $this->invoice->id)->count())->toBe(2);
});

it('denies the invoice panel to other roles and 404s for another branch', function (string $who) {
    $this->actingAs($this->w[$who])->getJson(route('billing.refunds.for-invoice', $this->invoice))->assertForbidden();
})->with(['doctor', 'nurse', 'lab', 'pharmacist', 'receptionist']);

it('404s the invoice panel for an invoice in another branch', function () {
    $foreign = refundForeignPayment();

    $this->actingAs($this->w['billing'])->getJson(route('billing.refunds.for-invoice', $foreign->invoice_id))->assertNotFound();
    expect(AuditLog::query()->where('action', 'billing.refund.viewed')->count())->toBe(0);
});

it('counts refunds awaiting this approver on the admin dashboard, excluding their own requests', function () {
    requestedVia($this->w['billing']);
    requestedVia($this->w['both']);

    $this->actingAs($this->w['admin'])->getJson(route('billing.refunds.pending'))->assertOk()->assertJson(['awaiting_approval' => 2]);
    $this->actingAs($this->w['both'])->getJson(route('billing.refunds.pending'))->assertOk()->assertJson(['awaiting_approval' => 1]);
    $this->actingAs($this->w['billing'])->getJson(route('billing.refunds.pending'))->assertForbidden();
});
