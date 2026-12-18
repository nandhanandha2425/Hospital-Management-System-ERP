<?php

namespace App\Policies;

use App\Models\Dispensing;
use App\Models\Prescription;
use App\Models\User;

/**
 * Pharmacy dispensing. The pharmacy screens need BOTH `prescriptions.view` (reading the prescription)
 * and `prescriptions.dispense` (the pharmacist's action), so doctors who can view prescriptions
 * do not get the pharmacy workspace. Branch is checked on every record.
 */
class DispensingPolicy extends BasePolicy
{
    /** Open a prescription in the pharmacy (the dispense form). */
    public function prepare(User $user, Prescription $prescription): bool
    {
        return $this->allows($user, 'prescriptions.view', $prescription) && $this->allows($user, 'prescriptions.dispense', $prescription);
    }

    /** Hand medicines against the prescription, or map a free-text line. */
    public function dispense(User $user, Prescription $prescription): bool
    {
        return $this->allows($user, 'prescriptions.dispense', $prescription);
    }

    /** The printable dispensing slip. */
    public function view(User $user, Dispensing $dispensing): bool
    {
        return $this->allows($user, 'prescriptions.view', $dispensing) && $this->allows($user, 'prescriptions.dispense', $dispensing);
    }
}
