<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum FeeStatus: string
{
    case Pending = 'pending';
    case Waived = 'waived';
    case Paid = 'paid';
}
