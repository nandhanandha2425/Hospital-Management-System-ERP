<?php

namespace App\Enums;

/** Dispensing status arrives in Phase 3; for now a prescription is active or cancelled. */
enum PrescriptionStatus: string
{
    case Active = 'active';
    case Cancelled = 'cancelled';
}
