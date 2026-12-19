<?php

namespace App\Enums;

/** Who booked the appointment. Stored as a plain string column (portable: no DB enum type). */
enum AppointmentSource: string
{
    case Staff = 'staff';
    case PatientPortal = 'patient_portal';
}
