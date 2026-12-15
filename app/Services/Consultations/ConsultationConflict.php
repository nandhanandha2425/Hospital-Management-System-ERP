<?php

namespace App\Services\Consultations;

use DomainException;

/** The consultation or its encounter is not in a state that allows the action (HTTP 409). */
class ConsultationConflict extends DomainException
{
    use RendersAsConflict;

    public static function signed(): self
    {
        return new self('This consultation is signed and can no longer be edited. Add an addendum instead.');
    }

    public static function notSigned(): self
    {
        return new self('Addenda can only be added to a signed consultation.');
    }

    public static function encounterClosed(): self
    {
        return new self('This visit is closed, so a consultation cannot be started or changed.');
    }
}
