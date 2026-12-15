<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum EncounterSource: string
{
    case Appointment = 'appointment';
    case WalkIn = 'walk_in';
}
