<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum InvoiceItemKind: string
{
    case Consultation = 'consultation';
    case Lab = 'lab';
    case Pharmacy = 'pharmacy';
    case Other = 'other';
}
