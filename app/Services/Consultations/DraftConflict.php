<?php

namespace App\Services\Consultations;

use App\Models\Consultation;
use DomainException;

/**
 * The draft changed since the client last loaded or saved it (another tab or
 * device). Carries the stored draft so the caller can offer to reload it.
 */
class DraftConflict extends DomainException
{
    use RendersAsConflict;

    public function __construct(public readonly Consultation $current)
    {
        parent::__construct('This draft was changed somewhere else since you last saved. Reload the saved version or keep your own.');
    }
}
