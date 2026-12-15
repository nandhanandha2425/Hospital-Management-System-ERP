<?php

namespace App\Policies;

use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\User;

/**
 * Consultations belong to one doctor. Doctors reach only their own
 * patients' consultations; staff who can view but not start consultations
 * (nurses) may read any in their branch. Admin, reception and billing hold
 * no `consultations.*` permission and are always refused.
 */
class ConsultationPolicy extends BasePolicy
{
    public function view(User $user, Consultation $consultation): bool
    {
        if (! $this->allows($user, 'consultations.view', $consultation)) {
            return false;
        }

        return $user->hasPermission('consultations.create') ? $this->owns($user, $consultation) : true;
    }

    /** Start (or resume) the consultation for an encounter: its own doctor only. */
    public function open(User $user, Encounter $encounter): bool
    {
        return $this->allows($user, 'consultations.create', $encounter)
            && (int) $encounter->doctor_id === (int) $user->id;
    }

    /** Autosave a draft. */
    public function update(User $user, Consultation $consultation): bool
    {
        return $this->allows($user, 'consultations.edit', $consultation) && $this->owns($user, $consultation);
    }

    public function sign(User $user, Consultation $consultation): bool
    {
        return $this->allows($user, 'consultations.sign', $consultation) && $this->owns($user, $consultation);
    }

    /** The same doctor, or a doctor who holds `consultations.sign`. */
    public function addAddendum(User $user, Consultation $consultation): bool
    {
        return $this->allows($user, 'consultations.edit', $consultation)
            && ($this->owns($user, $consultation) || $user->hasPermission('consultations.sign'));
    }

    /** Past-visit summaries for a patient (break-glass is decided by the PastVisits service). */
    public function viewHistory(User $user, Patient $patient): bool
    {
        return $this->allows($user, 'consultations.view', $patient);
    }

    private function owns(User $user, Consultation $consultation): bool
    {
        return (int) $consultation->doctor_id === (int) $user->id;
    }
}
