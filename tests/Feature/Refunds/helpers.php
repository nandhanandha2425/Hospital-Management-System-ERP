<?php

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\RefundStatus;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Shared fixtures for the refunds tests (synthetic data only). Invoices and
 * payments are created with the factories: issuing and taking payments belong
 * to the billing-core workstream.
 *
 * @return array<string, mixed>
 */
function refundWorld(): array
{
    $branch = Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main', 'is_active' => true]);
    $staff = fn (string ...$roles) => User::factory()->withRoles(...$roles)->inBranch($branch)->create();

    return [
        'branch' => $branch,
        'billing' => $staff('billing'),
        'billing2' => $staff('billing'),
        'admin' => $staff('admin'),
        'admin2' => $staff('admin'),
        // Holds BOTH billing.refunds.request and billing.refunds.approve.
        'both' => $staff('billing', 'admin'),
        'doctor' => $staff('doctor'),
        'nurse' => $staff('nurse'),
        'lab' => $staff('lab_technician'),
        'pharmacist' => $staff('pharmacist'),
        'receptionist' => $staff('receptionist'),
        'patient' => Patient::factory()->create(['branch_id' => $branch->id]),
    ];
}

/** An invoice (issued by default) of the world's patient. */
function refundInvoice(int $totalPaise = 50000, InvoiceStatus $status = InvoiceStatus::Issued, array $attrs = []): Invoice
{
    static $seq = 0;
    $w = test()->w;
    $seq++;
    $issued = $status !== InvoiceStatus::Draft;

    return Invoice::factory()->create([
        'branch_id' => $w['branch']->id,
        'patient_id' => $w['patient']->id,
        'status' => $status,
        'invoice_no' => $issued ? sprintf('INV/2026/%06d', $seq) : null,
        'subtotal_paise' => $totalPaise,
        'total_paise' => $totalPaise,
        'issued_at' => $issued ? now() : null,
        'issued_by' => $issued ? $w['billing']->id : null,
        'cancelled_at' => $status === InvoiceStatus::Cancelled ? now() : null,
        'cancelled_by' => $status === InvoiceStatus::Cancelled ? $w['billing']->id : null,
        'cancel_reason' => $status === InvoiceStatus::Cancelled ? 'Synthetic cancellation' : null,
        ...$attrs,
    ]);
}

function refundPayment(Invoice $invoice, int $amountPaise = 50000): Payment
{
    return Payment::factory()->create([
        'branch_id' => $invoice->branch_id,
        'invoice_id' => $invoice->id,
        'amount_paise' => $amountPaise,
        'method' => PaymentMethod::Cash,
        'received_by' => test()->w['billing']->id,
    ]);
}

/** A stored refund row in any state, created directly (bypassing the service) for read-side tests. */
function refundRow(Payment $payment, int $amountPaise, RefundStatus $status = RefundStatus::Requested, ?User $requester = null, ?User $decider = null): Refund
{
    $w = test()->w;
    $decided = $status !== RefundStatus::Requested;

    return Refund::factory()->create([
        'branch_id' => $payment->branch_id,
        'payment_id' => $payment->id,
        'invoice_id' => $payment->invoice_id,
        'amount_paise' => $amountPaise,
        'status' => $status,
        'requested_by' => ($requester ?? $w['billing'])->id,
        'requested_at' => now(),
        'decided_by' => $decided ? ($decider ?? $w['admin'])->id : null,
        'decided_at' => $decided ? now() : null,
        'refund_method' => $status === RefundStatus::Approved ? 'cash' : null,
        'decision_note' => $status === RefundStatus::Rejected ? 'Synthetic rejection note' : null,
    ]);
}

/** A second branch with an issued, paid invoice there. */
function refundForeignPayment(): Payment
{
    $other = Branch::query()->firstOrCreate(['code' => 'BR2'], ['name' => 'Second', 'is_active' => true]);
    $user = Auth::user();
    Auth::forgetUser();

    $invoice = Invoice::factory()->create([
        'branch_id' => $other->id,
        'status' => InvoiceStatus::Issued,
        'invoice_no' => 'INV/2026/900001',
        'subtotal_paise' => 30000,
        'total_paise' => 30000,
        'issued_at' => now(),
    ]);
    $payment = Payment::factory()->create(['branch_id' => $other->id, 'invoice_id' => $invoice->id, 'amount_paise' => 30000]);

    if ($user !== null) {
        Auth::setUser($user);
    }

    return $payment;
}

/** Make a user the authenticated one (audit attribution and branch scope) and return them. */
function refundActor(User $user): User
{
    Auth::setUser($user);

    return $user;
}
