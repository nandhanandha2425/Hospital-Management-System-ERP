<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;

/**
 * Patients: permission from config/permissions.php plus the record's branch.
 * Another branch's patient is not found at all (404) through the branch
 * scope; these checks are the second line.
 */
class PatientPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'patients.view');
    }

    public function view(User $user, Patient $patient): bool
    {
        return $this->allows($user, 'patients.view', $patient);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'patients.create');
    }

    public function update(User $user, Patient $patient): bool
    {
        return $this->allows($user, 'patients.edit', $patient);
    }

    public function merge(User $user, Patient $patient): bool
    {
        return $this->allows($user, 'patients.merge', $patient);
    }
}
