<?php

namespace App\Enums;

/** What happened to an admission. Stored as a plain string column. */
enum AdmissionEventType: string
{
    case Admitted = 'admitted';
    case Transferred = 'transferred';
    case Discharged = 'discharged';
}
