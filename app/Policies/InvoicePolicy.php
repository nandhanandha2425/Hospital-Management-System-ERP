<?php

namespace App\Policies;

use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\User;

/**
 * Invoices (docs/billing.md). Permission plus branch; the services re-check
 * state (draft only for edits, issued only for payments) on locked rows.
 */
class InvoicePolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'billing.invoices.view');
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $this->allows($user, 'billing.invoices.view', $invoice);
    }

    /** Open a draft for an encounter of the user's branch. */
    public function create(User $user, ?Encounter $encounter = null): bool
    {
        return $this->allows($user, 'billing.invoices.create', $encounter);
    }

    /** Lines, discount, issue and cancel. The draft-only rule lives in InvoiceService. */
    public function update(User $user, Invoice $invoice): bool
    {
        return $this->allows($user, 'billing.invoices.edit', $invoice);
    }

    /** Record a payment. Issued-only and the balance rule live in PaymentService. */
    public function pay(User $user, Invoice $invoice): bool
    {
        return $this->allows($user, 'billing.payments.create', $invoice);
    }
}
