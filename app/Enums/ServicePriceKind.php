<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum ServicePriceKind: string
{
    case Consultation = 'consultation';
    case LabTest = 'lab_test';
    case Other = 'other';
}
