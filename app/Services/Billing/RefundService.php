<?php

namespace App\Services\Billing;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\RefundStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\Rbac\Approvals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Refunds with two-person approval (docs/refunds.md, docs/phase3-contract.md).
 *
 * Safety rules enforced HERE (controllers and policies only pre-check):
 * - Every write runs in one transaction and locks rows in the same order:
 *   invoice -> payment -> refund. State is re-checked on the locked rows.
 * - Request: the refundable amount (payment - approved - still requested) is
 *   computed AFTER locking the payment, so two concurrent requests can never
 *   add up to more than the payment.
 * - Approve/reject read `requested_by` from the LOCKED refund row and call
 *   Approvals::canApproveRefund(): the requester can never decide their own
 *   request, whatever roles they hold or what the request body says.
 * - Only a `requested` refund can be decided; anything else is a 409.
 * - Audit metadata holds ids, amounts and user ids only (no patient data).
 */
class RefundService
{
    public const MIN_REASON = 5;

    /** Request a refund of part or all of one payment. */
    public function request(Payment $payment, User $by, int $amountPaise, string $reason, ?string $idempotencyKey = null): Refund
    {
        $this->assertHolds($by, 'billing.refunds.request', (int) $payment->branch_id);
        $reason = $this->text($reason, 'reason');

        if ($amountPaise <= 0) {
            throw ValidationException::withMessages(['amount_paise' => 'Enter an amount greater than zero.']);
        }

        return DB::transaction(function () use ($payment, $by, $amountPaise, $reason, $idempotencyKey) {
            $invoice = $this->lockInvoice((int) $payment->invoice_id, $by);
            $locked = $this->lockPayment((int) $payment->getKey(), $invoice, $by);

            // A repeated click or a retried request carries the same key: return the first request, create nothing new.
            if ($idempotencyKey !== null && ($existing = Refund::query()->where('payment_id', $locked->id)->where('idempotency_key', $idempotencyKey)->first()) !== null) {
                return $existing;
            }

            if ($invoice->status !== InvoiceStatus::Issued) {
                throw RefundConflict::invoiceNotIssued();
            }

            $refundable = RefundAmounts::forPayment($locked)['refundable'];

            if ($amountPaise > $refundable) {
                throw ValidationException::withMessages([
                    'amount_paise' => $refundable === 0
                        ? 'Nothing is left to refund on this payment (approved and pending refunds already cover it).'
                        : 'The amount is more than can still be refunded on this payment.',
                ]);
            }

            $refund = Refund::query()->create([
                'branch_id' => $locked->branch_id,
                'invoice_id' => $invoice->id,
                'payment_id' => $locked->id,
                'amount_paise' => $amountPaise,
                'reason' => $reason,
                'status' => RefundStatus::Requested,
                'requested_by' => $by->id,
                'requested_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);

            audit('billing.refund.requested', $refund, $reason, [
                'invoice_id' => $invoice->id,
                'payment_id' => $locked->id,
                'amount_paise' => $amountPaise,
                'requested_by' => $by->id,
            ]);

            return $refund;
        });
    }

    /** Second-person approval: records how the money went back. */
    public function approve(Refund $refund, User $by, string $method, ?string $note = null): Refund
    {
        $this->assertHolds($by, 'billing.refunds.approve', (int) $refund->branch_id);

        $method = PaymentMethod::tryFrom($method)
            ?? throw ValidationException::withMessages(['refund_method' => 'Choose how the money was returned.']);
        $note = $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 255);

        return DB::transaction(function () use ($refund, $by, $method, $note) {
            [$locked, $payment] = $this->lockForDecision($refund, $by);

            // Defence in depth: a requested refund already reserves its amount, so this only
            // fails if a raw write ever slipped past request(). Never approve more than was paid.
            $approved = RefundAmounts::forPayment($payment)['approved'];
            if ($approved + (int) $locked->amount_paise > (int) $payment->amount_paise) {
                throw RefundConflict::exceedsPayment();
            }

            $locked->forceFill([
                'status' => RefundStatus::Approved,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $note,
                'refund_method' => $method->value,
            ])->save();

            audit('billing.refund.approved', $locked, $note, [
                'invoice_id' => $locked->invoice_id,
                'payment_id' => $locked->payment_id,
                'amount_paise' => $locked->amount_paise,
                'refund_method' => $method->value,
                'requested_by' => $locked->requested_by,
                'decided_by' => $by->id,
            ]);

            return $locked;
        });
    }

    /** Second-person rejection: a note is required and releases the reserved amount. */
    public function reject(Refund $refund, User $by, string $note): Refund
    {
        $this->assertHolds($by, 'billing.refunds.approve', (int) $refund->branch_id);
        $note = $this->text($note, 'decision_note');

        return DB::transaction(function () use ($refund, $by, $note) {
            [$locked] = $this->lockForDecision($refund, $by);

            $locked->forceFill([
                'status' => RefundStatus::Rejected,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ])->save();

            audit('billing.refund.rejected', $locked, $note, [
                'invoice_id' => $locked->invoice_id,
                'payment_id' => $locked->payment_id,
                'amount_paise' => $locked->amount_paise,
                'requested_by' => $locked->requested_by,
                'decided_by' => $by->id,
            ]);

            return $locked;
        });
    }

    /** Whether the UI may offer approve/reject on this refund to this user (the service re-checks on the locked row). */
    public static function canDecide(User $user, Refund $refund): bool
    {
        return $refund->status === RefundStatus::Requested
            && $user->belongsToBranch((int) $refund->branch_id)
            && Approvals::canApproveRefund($user, (int) $refund->requested_by);
    }

    /**
     * Lock invoice -> payment -> refund, then check segregation of duties and
     * state on the locked refund row. Identifiers come from the stored row,
     * re-read under the lock, never from the caller's model or request data.
     *
     * @return array{0: Refund, 1: Payment}
     */
    private function lockForDecision(Refund $refund, User $by): array
    {
        $stored = Refund::acrossBranches()->whereKey($refund->getKey())->firstOrFail();

        $invoice = $this->lockInvoice((int) $stored->invoice_id, $by);
        $payment = $this->lockPayment((int) $stored->payment_id, $invoice, $by);

        $locked = Refund::acrossBranches()
            ->whereKey($stored->getKey())
            ->where('payment_id', $stored->payment_id)
            ->where('invoice_id', $invoice->id)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $by->belongsToBranch((int) $locked->branch_id)) {
            throw new AuthorizationException;
        }

        // Segregation of duties against the STORED requester.
        if (! Approvals::canApproveRefund($by, (int) $locked->requested_by)) {
            throw new AuthorizationException('You cannot approve or reject a refund you requested.');
        }

        if ($locked->status !== RefundStatus::Requested) {
            throw RefundConflict::alreadyDecided();
        }

        if ($invoice->status !== InvoiceStatus::Issued) {
            throw RefundConflict::invoiceNotIssued();
        }

        return [$locked, $payment];
    }

    private function lockInvoice(int $invoiceId, User $by): Invoice
    {
        $invoice = Invoice::acrossBranches()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();

        if (! $by->belongsToBranch((int) $invoice->branch_id)) {
            throw new AuthorizationException;
        }

        return $invoice;
    }

    private function lockPayment(int $paymentId, Invoice $invoice, User $by): Payment
    {
        $payment = Payment::acrossBranches()
            ->whereKey($paymentId)
            ->where('invoice_id', $invoice->id)
            ->where('branch_id', $invoice->branch_id)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $by->belongsToBranch((int) $payment->branch_id)) {
            throw new AuthorizationException;
        }

        return $payment;
    }

    private function assertHolds(User $user, string $permission, int $branchId): void
    {
        if (! $user->hasPermission($permission) || ! $user->belongsToBranch($branchId)) {
            throw new AuthorizationException;
        }
    }

    private function text(string $text, string $field): string
    {
        $text = trim($text);

        if (mb_strlen($text) < self::MIN_REASON) {
            throw ValidationException::withMessages([$field => 'Enter at least '.self::MIN_REASON.' characters.']);
        }

        return mb_substr($text, 0, 255);
    }
}
