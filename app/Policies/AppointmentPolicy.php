<?php

namespace App\Policies;

use App\Models\Appointment;
use App\Models\User;

/**
 * Permission AND branch. A doctor without front-desk rights (no
 * `appointments.create`) sees only their own appointments.
 * Auto-discovered by Laravel (App\Models\Appointment -> App\Policies\AppointmentPolicy).
 */
class AppointmentPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'appointments.view');
    }

    public function view(User $user, Appointment $appointment): bool
    {
        return $this->allows($user, 'appointments.view', $appointment)
            && (! self::seesOwnOnly($user) || $appointment->doctor_id === $user->id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'appointments.create');
    }

    public function cancel(User $user, Appointment $appointment): bool
    {
        return $this->allows($user, 'appointments.cancel', $appointment);
    }

    public function reschedule(User $user, Appointment $appointment): bool
    {
        return $this->allows($user, 'appointments.edit', $appointment);
    }

    public function markNoShow(User $user, Appointment $appointment): bool
    {
        return $this->allows($user, 'appointments.edit', $appointment);
    }

    /** Doctors without front-desk rights see only their own list. */
    public static function seesOwnOnly(User $user): bool
    {
        return $user->hasRole('doctor') && ! $user->hasPermission('appointments.create');
    }
}
