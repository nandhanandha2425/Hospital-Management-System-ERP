<?php

namespace App\Services\Billing;

use App\Enums\FeeStatus;
use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Records a payment against an issued invoice. The invoice row is locked while
 * the balance is checked, so two cashiers cannot overpay. Each payment gets a
 * receipt number (RCT series) and is immutable afterwards.
 */
class PaymentService
{
    public function __construct(private readonly NumberSequence $numbers) {}

    public function record(User $actor, Invoice $invoice, int $amountPaise, PaymentMethod $method, ?string $reference, ?string $idempotencyKey = null): Payment
    {
        Gate::forUser($actor)->authorize('pay', $invoice);
        $reference = $reference !== null && trim($reference) !== '' ? trim($reference) : null;
        if (in_array($method, [PaymentMethod::Card, PaymentMethod::Upi], true) && $reference === null) {
            throw ValidationException::withMessages(['reference' => 'Enter the card slip or UPI transaction reference.']);
        }
        if ($amountPaise <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than zero.']);
        }

        return DB::transaction(function () use ($actor, $invoice, $amountPaise, $method, $reference, $idempotencyKey) {
            // Lock order is encounter, then invoice, as in InvoiceService (a full payment may update the encounter's fee status).
            $encounter = $invoice->encounter_id !== null ? Encounter::query()->lockForUpdate()->findOrFail($invoice->encounter_id) : null;
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            // A repeated click or a retried request carries the same key: return the first payment, record nothing new.
            if ($idempotencyKey !== null && ($existing = Payment::query()->where('invoice_id', $locked->id)->where('idempotency_key', $idempotencyKey)->first()) !== null) {
                return $existing;
            }
            if ($locked->status !== InvoiceStatus::Issued) {
                throw ValidationException::withMessages(['invoice' => 'Payments can only be recorded against an issued invoice.']);
            }
            $balance = InvoiceTotals::for($locked)->balance();
            if ($amountPaise > $balance) {
                throw ValidationException::withMessages(['amount' => 'The amount is more than the balance due ('.Money::format(max(0, $balance)).').']);
            }
            $payment = Payment::create([
                'branch_id' => $locked->branch_id,
                'invoice_id' => $locked->id,
                'receipt_no' => $this->numbers->next((int) $locked->branch_id, NumberSequence::RECEIPT),
                'amount_paise' => $amountPaise,
                'method' => $method,
                'reference' => $reference,
                'received_by' => $actor->id,
                'received_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);
            $after = InvoiceTotals::for($locked);
            $feePaid = $encounter !== null && $this->settleConsultationFee($locked, $encounter, $after);
            audit('billing.payment.recorded', $payment, null, [
                'invoice_id' => $locked->id,
                'payment_id' => $payment->id,
                'receipt_no' => $payment->receipt_no,
                'amount_paise' => $amountPaise,
                'method' => $method->value,
                'balance_paise' => $after->balance(),
                'fee_status_paid' => $feePaid,
            ]);

            return $payment;
        }, 3);
    }

    /** Invoice with a consultation line now paid in full: the encounter's fee becomes `paid`. */
    private function settleConsultationFee(Invoice $invoice, Encounter $encounter, InvoiceTotals $totals): bool
    {
        if (! $totals->isFullyPaid()) {
            return false;
        }
        $hasConsultation = $invoice->items()->where('kind', InvoiceItemKind::Consultation->value)
            ->where('source_type', InvoiceBuilder::SOURCE_ENCOUNTER)->where('source_id', $encounter->id)->exists();
        if (! $hasConsultation || $encounter->fee_status !== FeeStatus::Pending) {
            return false;
        }
        $encounter->update(['fee_status' => FeeStatus::Paid]);

        return true;
    }
}
