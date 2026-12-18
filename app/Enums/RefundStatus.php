<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum RefundStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
