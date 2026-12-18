<?php

namespace App\Policies;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;

/**
 * Refunds (docs/refunds.md). Pre-checks for the HTTP layer; RefundService
 * re-checks state and the requester/approver rule on locked rows.
 *
 * Payment- and invoice-level abilities take the class first, e.g.
 * `$user->can('request', [Refund::class, $payment])`, so billing-core keeps
 * the Payment and Invoice policies to itself.
 */
class RefundPolicy extends BasePolicy
{
    /** The refunds list: requesters see their own requests, approvers see all in their branches. */
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'billing.refunds.request') || $this->allows($user, 'billing.refunds.approve');
    }

    /** The refund panel of one invoice. */
    public function viewForInvoice(User $user, Invoice $invoice): bool
    {
        return $this->allows($user, 'billing.refunds.request', $invoice) || $this->allows($user, 'billing.refunds.approve', $invoice);
    }

    public function request(User $user, Payment $payment): bool
    {
        return $this->allows($user, 'billing.refunds.request', $payment);
    }

    /** Approver holds the permission, is in the branch, and did NOT request the refund. */
    public function approve(User $user, Refund $refund): bool
    {
        return $this->allows($user, 'billing.refunds.approve', $refund)
            && $this->canApproveRefund($user, (int) $refund->requested_by);
    }

    public function reject(User $user, Refund $refund): bool
    {
        return $this->approve($user, $refund);
    }

    /** UI hint only: whether a request form makes sense for this invoice. */
    public static function invoiceAcceptsRefunds(Invoice $invoice): bool
    {
        return $invoice->status === InvoiceStatus::Issued;
    }
}
