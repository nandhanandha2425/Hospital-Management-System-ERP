<?php

namespace App\Enums;

/**
 * Sample/result lifecycle of one ordered test (stored as a plain string).
 * ordered -> collected -> received -> entered -> approved
 * rejected samples return to `ordered` for recollection (rejection_count++).
 * `entered` -> `received` when the approver returns a result for correction.
 */
enum LabItemStatus: string
{
    case Ordered = 'ordered';
    case Collected = 'collected';
    case Received = 'received';
    case Rejected = 'rejected';
    case Entered = 'entered';
    case Approved = 'approved';
    case Cancelled = 'cancelled';
}
