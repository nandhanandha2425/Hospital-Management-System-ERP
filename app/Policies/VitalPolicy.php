<?php

namespace App\Policies;

use App\Models\Encounter;
use App\Models\User;
use App\Models\Vital;

/**
 * Reception and nurses record and correct vitals; doctors only read them.
 * Whether a correction is in place or a new row is decided by VitalsService.
 */
class VitalPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'vitals.view');
    }

    /** Record vitals for an encounter. */
    public function create(User $user, Encounter $encounter): bool
    {
        return $this->allows($user, 'vitals.create', $encounter);
    }

    public function update(User $user, Vital $vital): bool
    {
        return $this->allows($user, 'vitals.edit', $vital);
    }
}
