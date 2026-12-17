<?php

namespace App\Models\Exceptions;

use LogicException;

/**
 * Thrown when code tries to change or delete a record that is immutable by
 * design: a signed consultation, or a consultation addendum.
 */
final class ImmutableRecordException extends LogicException
{
    public static function signedConsultation(): self
    {
        return new self('A signed consultation cannot be changed or deleted. Add an addendum instead.');
    }

    public static function addendum(string $operation): self
    {
        return new self("Consultation addenda are append-only: {$operation} is not allowed.");
    }

    public static function appendOnly(string $record, string $operation): self
    {
        return new self("{$record} records are append-only: {$operation} is not allowed.");
    }
}
