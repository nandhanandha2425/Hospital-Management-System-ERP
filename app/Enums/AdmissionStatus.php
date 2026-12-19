<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum AdmissionStatus: string
{
    case Admitted = 'admitted';
    case Discharged = 'discharged';
}
