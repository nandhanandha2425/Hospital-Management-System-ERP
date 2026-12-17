<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Cancelled = 'cancelled';
}
