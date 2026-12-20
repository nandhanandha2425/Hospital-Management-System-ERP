<?php

namespace App\Enums;

/**
 * State of a patient portal account's link to a patient record in one branch.
 * Only `active` links grant access to records. Stored as a plain string column.
 */
enum PatientLinkStatus: string
{
    /** Looks like an existing record: Reception must confirm who this is. */
    case Pending = 'pending';
    case Active = 'active';
    /** Reception could not confirm the identity online. */
    case Rejected = 'rejected';
}
