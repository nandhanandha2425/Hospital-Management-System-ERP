<?php

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;

/** Receipts: whoever may view invoices may view and print a receipt of their branch. */
class PaymentPolicy extends BasePolicy
{
    public function view(User $user, Payment $payment): bool
    {
        return $this->allows($user, 'billing.invoices.view', $payment);
    }
}
