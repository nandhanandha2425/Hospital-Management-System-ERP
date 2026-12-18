<?php

namespace App\Models\Exceptions;

use LogicException;

/**
 * Thrown by the Refund model guard: a decided refund is frozen, the only
 * allowed change is `requested -> approved|rejected` with the decision fields,
 * the approver must differ from the requester, and no refund is ever deleted.
 */
final class ImmutableRefundException extends LogicException
{
    public static function frozen(string $status): self
    {
        return new self("A {$status} refund cannot be changed.");
    }

    public static function field(string $column): self
    {
        return new self("The refund field \"{$column}\" cannot be changed.");
    }

    public static function transition(string $from, string $to): self
    {
        return new self("A refund cannot move from {$from} to {$to}.");
    }

    public static function selfApproval(): self
    {
        return new self('A refund must be approved by someone other than the requester, with a method and time recorded.');
    }

    public static function incompleteDecision(string $status): self
    {
        return new self("A {$status} refund needs the decider, the time and the required decision fields.");
    }

    public static function invalidCreate(): self
    {
        return new self('A refund must be created as a valid request (positive amount, requester, time) or a complete decision.');
    }

    public static function delete(): self
    {
        return new self('Refunds are never deleted.');
    }
}
