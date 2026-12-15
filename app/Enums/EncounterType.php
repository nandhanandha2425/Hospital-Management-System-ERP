<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum EncounterType: string
{
    case Opd = 'OPD';
    case Ipd = 'IPD';
}
