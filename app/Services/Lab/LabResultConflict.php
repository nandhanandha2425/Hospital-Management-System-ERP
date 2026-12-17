<?php

namespace App\Services\Lab;

use App\Services\Consultations\RendersAsConflict;
use DomainException;

/** The lab item or result is not in a state that allows the action (HTTP 409). */
class LabResultConflict extends DomainException
{
    use RendersAsConflict;

    public static function notAwaitingEntry(): self
    {
        return new self('This test is not waiting for a result. It may already have been entered by someone else.');
    }

    public static function notAwaitingApproval(): self
    {
        return new self('This result is no longer waiting for approval. It may already have been approved or returned.');
    }

    public static function notApproved(): self
    {
        return new self('Only an approved result can be amended, and not while another correction is waiting for approval.');
    }
}
