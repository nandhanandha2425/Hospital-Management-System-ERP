<?php

namespace App\Services\Opd;

use App\Enums\EncounterStatus;
use DomainException;

class InvalidEncounterTransition extends DomainException
{
    public static function between(EncounterStatus $from, EncounterStatus $to): self
    {
        return new self("An encounter cannot move from {$from->value} to {$to->value}.");
    }
}
