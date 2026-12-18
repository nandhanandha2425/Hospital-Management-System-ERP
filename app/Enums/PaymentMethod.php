<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case Upi = 'upi';
    case Other = 'other';
}
