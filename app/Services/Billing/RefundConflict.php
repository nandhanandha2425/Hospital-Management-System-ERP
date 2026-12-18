<?php

namespace App\Services\Billing;

use App\Services\Consultations\RendersAsConflict;
use DomainException;

/** The refund is not in a state that allows the action (HTTP 409 for JSON, form error otherwise). */
class RefundConflict extends DomainException
{
    use RendersAsConflict;

    public static function alreadyDecided(): self
    {
        return new self('This refund has already been approved or rejected. Refresh to see the decision.');
    }

    public static function exceedsPayment(): self
    {
        return new self('Approving this refund would return more than the payment. Reject it instead.');
    }

    public static function invoiceNotIssued(): self
    {
        return new self('Refunds can only be made on an issued invoice.');
    }
}
