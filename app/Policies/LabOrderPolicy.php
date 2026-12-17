<?php

namespace App\Policies;

use App\Models\Encounter;
use App\Models\User;

class LabOrderPolicy extends BasePolicy
{
    public function forEncounter(User $user, Encounter $encounter): bool
    {
        return $this->allows($user, 'lab.orders.view', $encounter)
            && (! $user->hasPermission('lab.orders.create') || $encounter->doctor_id == $user->id);
    }

    public function order(User $user, Encounter $encounter): bool
    {
        return $this->allows($user, 'lab.orders.create', $encounter) && $encounter->doctor_id == $user->id;
    }
}
