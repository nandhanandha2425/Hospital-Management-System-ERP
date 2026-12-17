<?php

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\ServicePrice;

it('builds the Phase 3 billing factories', function () {
    $invoice = Invoice::factory()->create();
    InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'branch_id' => $invoice->branch_id]);
    $payment = Payment::factory()->create(['invoice_id' => $invoice->id, 'branch_id' => $invoice->branch_id]);
    $refund = Refund::factory()->create(['payment_id' => $payment->id, 'branch_id' => $invoice->branch_id]);
    ServicePrice::factory()->create();

    expect($invoice->items)->toHaveCount(1)->and($invoice->payments)->toHaveCount(1)
        ->and($refund->invoice_id)->toBe($invoice->id);
    expect(fn () => $payment->update(['amount_paise' => 1]))->toThrow(LogicException::class);
});
