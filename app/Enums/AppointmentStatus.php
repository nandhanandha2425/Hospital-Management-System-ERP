<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum AppointmentStatus: string
{
    case Booked = 'booked';
    case CheckedIn = 'checked_in';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';
    case Completed = 'completed';
}
