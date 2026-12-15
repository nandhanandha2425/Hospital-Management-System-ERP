<?php

namespace App\Services\Vitals;

use App\Services\Consultations\RendersAsConflict;
use DomainException;

class VitalsNotEditable extends DomainException
{
    use RendersAsConflict;

    public static function encounterClosed(): self
    {
        return new self('Vitals can only be recorded or corrected while the patient is waiting or in consultation.');
    }

    public static function alreadyCorrected(): self
    {
        return new self('These readings were already corrected. Correct the newer entry instead.');
    }
}
