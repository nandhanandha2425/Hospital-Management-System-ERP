<?php

namespace App\Policies;

use App\Models\Prescription;
use App\Models\User;

class PrescriptionPolicy extends BasePolicy
{
    public function view(User $user, Prescription $prescription): bool
    {
        return $this->allows($user, 'prescriptions.view', $prescription);
    }

    public function update(User $user, Prescription $prescription): bool
    {
        return $this->allows($user, 'prescriptions.edit', $prescription) && (int) $prescription->doctor_id === (int) $user->id;
    }

    public function cancel(User $user, Prescription $prescription): bool
    {
        return $this->allows($user, 'prescriptions.cancel', $prescription) && (int) $prescription->doctor_id === (int) $user->id;
    }
}
