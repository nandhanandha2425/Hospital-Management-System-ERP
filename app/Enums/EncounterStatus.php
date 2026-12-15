<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum EncounterStatus: string
{
    case Waiting = 'waiting';
    case InConsult = 'in_consult';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
