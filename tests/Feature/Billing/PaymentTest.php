<?php

use App\Enums\FeeStatus;
use App\Enums\PaymentMethod;
use App\Models\AuditLog;
use App\Models\Exceptions\ImmutableRecordException;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\Billing\InvoiceBuilder;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\InvoiceTotals;
use App\Services\Billing\PaymentService;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Helpers.php';

beforeEach(fn () => config()->set('inertia.testing.page_paths', [resource_path('js/pages')]));

it('records a cash payment in rupees, gives it a receipt number and audits it', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $invoice = issuedInvoice($user);

    $this->post(route('billing.payments.store', $invoice), ['amount' => '150.50', 'method' => 'cash'])
        ->assertRedirect(route('billing.invoices.show', $invoice))->assertSessionHasNoErrors();

    $payment = Payment::query()->sole();
    expect($payment->amount_paise)->toBe(15050)
        ->and($payment->method)->toBe(PaymentMethod::Cash)
        ->and($payment->receipt_no)->toMatch('#^RCT/\d{4}/000001$#')
        ->and($payment->received_by)->toBe($user->id)
        ->and(InvoiceTotals::for($invoice)->balance())->toBe(30000 - 15050);
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.payment.recorded', 'entity_id' => (string) $payment->id, 'user_id' => $user->id]);
});

it('refuses an overpayment', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $invoice = issuedInvoice($user);

    $this->post(route('billing.payments.store', $invoice), ['amount' => '300.01', 'method' => 'cash'])->assertSessionHasErrors('amount');
    payInvoice($user, $invoice, 20000);
    $this->post(route('billing.payments.store', $invoice), ['amount' => '100.01', 'method' => 'cash'])->assertSessionHasErrors('amount');
    expect(fn () => payInvoice($user, $invoice, 10001))->toThrow(ValidationException::class);

    expect(Payment::query()->sum('amount_paise'))->toEqual(20000);
});

it('refuses zero, negative and loosely written amounts', function (mixed $amount) {
    $user = billingStaff();
    $this->actingAs($user);
    $invoice = issuedInvoice($user);

    $this->postJson(route('billing.payments.store', $invoice), ['amount' => $amount, 'method' => 'cash'])->assertUnprocessable();
    expect(Payment::query()->count())->toBe(0);
})->with(['0', '0.00', '-10', '10.001', '1,000', 'Rs 10', '1e3', '10.', 12.5, 100]);

it('refuses a payment on a draft or a cancelled invoice', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $service = app(InvoiceService::class);
    $draft = $service->createForEncounter($user, billableEncounter());
    $cancelled = issuedInvoice($user);
    $service->cancel($user, $cancelled, 'Synthetic: billed in error');

    $this->post(route('billing.payments.store', $draft), ['amount' => '10', 'method' => 'cash'])->assertSessionHasErrors('invoice');
    $this->post(route('billing.payments.store', $cancelled), ['amount' => '10', 'method' => 'cash'])->assertSessionHasErrors('invoice');
    expect(Payment::query()->count())->toBe(0);
});

it('requires a reference for card and UPI payments', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $invoice = issuedInvoice($user);

    $this->post(route('billing.payments.store', $invoice), ['amount' => '10', 'method' => 'card'])->assertSessionHasErrors('reference');
    $this->post(route('billing.payments.store', $invoice), ['amount' => '10', 'method' => 'upi', 'reference' => '   '])->assertSessionHasErrors('reference');
    $this->post(route('billing.payments.store', $invoice), ['amount' => '10', 'method' => 'cheque'])->assertSessionHasErrors('method');
    expect(fn () => app(PaymentService::class)->record($user, $invoice, 1000, PaymentMethod::Card, ' '))->toThrow(ValidationException::class);
    expect(Payment::query()->count())->toBe(0);

    $this->post(route('billing.payments.store', $invoice), ['amount' => '10', 'method' => 'upi', 'reference' => 'UPI-SYNTH-0001'])->assertSessionHasNoErrors();
    $this->post(route('billing.payments.store', $invoice), ['amount' => '10', 'method' => 'other'])->assertSessionHasNoErrors();
    expect(Payment::query()->pluck('reference')->all())->toBe(['UPI-SYNTH-0001', null]);
});

it('settles the invoice with two payments and marks the consultation fee paid', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $invoice = issuedInvoice($user);
    $encounter = $invoice->encounter;

    payInvoice($user, $invoice, 10000);
    expect($encounter->refresh()->fee_status)->toBe(FeeStatus::Pending);

    $this->post(route('billing.payments.store', $invoice), ['amount' => '200', 'method' => 'card', 'reference' => 'SLIP-42'])->assertSessionHasNoErrors();

    expect(InvoiceTotals::for($invoice)->balance())->toBe(0)
        ->and($encounter->refresh()->fee_status)->toBe(FeeStatus::Paid)
        ->and(Payment::query()->orderBy('id')->pluck('receipt_no')->map(fn ($n) => substr($n, -6))->all())->toBe(['000001', '000002']);
    $this->post(route('billing.payments.store', $invoice), ['amount' => '0.01', 'method' => 'cash'])->assertSessionHasErrors('amount');
});

it('does not mark the fee paid for an invoice without the consultation line', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $encounter = billableEncounter();
    $service = app(InvoiceService::class);
    $draft = $service->createForEncounter($user, $encounter, []);
    $service->addOtherLine($user, $draft, 'Dressing', 1, 5000);
    $invoice = $service->issue($user, $draft);

    payInvoice($user, $invoice, 5000);
    expect($encounter->refresh()->fee_status)->toBe(FeeStatus::Pending);
});

it('keeps payments immutable', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $payment = payInvoice($user, issuedInvoice($user), 1000);

    expect(fn () => $payment->update(['amount_paise' => 1]))->toThrow(ImmutableRecordException::class)
        ->and(fn () => $payment->delete())->toThrow(ImmutableRecordException::class);
});

it('waives a pending consultation fee only with a reason, and audits it', function () {
    $user = billingStaff();
    $encounter = billableEncounter();

    $this->actingAs($user)->post(route('billing.fee.waive', $encounter), ['reason' => ''])->assertSessionHasErrors('reason');
    expect($encounter->refresh()->fee_status)->toBe(FeeStatus::Pending);

    $this->post(route('billing.fee.waive', $encounter), ['reason' => 'Synthetic: staff dependant'])->assertSessionHasNoErrors();
    expect($encounter->refresh()->fee_status)->toBe(FeeStatus::Waived);
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.fee.waived', 'entity_id' => (string) $encounter->id, 'reason' => 'Synthetic: staff dependant']);

    // A waived fee is not offered as a line and cannot be waived again.
    expect(collect(app(InvoiceBuilder::class)->proposals($encounter))->pluck('source_type')->all())->not->toContain('encounter');
    $this->post(route('billing.fee.waive', $encounter), ['reason' => 'again please'])->assertSessionHasErrors('encounter');
});

it('refuses to waive a fee that is already on an invoice', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $encounter = billableEncounter();
    app(InvoiceService::class)->createForEncounter($user, $encounter);

    $this->post(route('billing.fee.waive', $encounter), ['reason' => 'Synthetic: hardship'])->assertSessionHasErrors('encounter');
    expect($encounter->refresh()->fee_status)->toBe(FeeStatus::Pending);
});

it('audits receipt and invoice views, including the print views', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $invoice = issuedInvoice($user);
    $payment = payInvoice($user, $invoice, 12345);

    $this->get(route('billing.receipts.show', $payment))->assertOk()
        ->assertSee($payment->receipt_no)->assertSee('Rs 123.45')->assertSee($invoice->patient->uhid)->assertSee('Rs 176.55');
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.receipt.viewed', 'entity_type' => Payment::class, 'entity_id' => (string) $payment->id]);

    $this->get(route('billing.invoices.print', $invoice))->assertOk()
        ->assertSee($invoice->invoice_no)->assertSee('Rs 300.00')->assertSee('Rs 176.55')->assertSee(config('app.name'));
    $this->get(route('billing.invoices.show', $invoice))->assertOk();
    expect(AuditLog::query()->where('action', 'billing.invoice.viewed')->where('entity_id', (string) $invoice->id)->count())->toBe(2);
    expect(Invoice::query()->count())->toBe(1);
});
