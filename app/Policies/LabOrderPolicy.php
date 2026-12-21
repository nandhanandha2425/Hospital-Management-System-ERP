<?php

namespace App\Policies;

use App\Models\Encounter;
use App\Models\LabOrder;
use App\Models\User;
use App\Services\Lab\ReleaseCoverageService;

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

    public function manageReleaseCoverage(User $user, LabOrder $order): bool
    {
        return $this->allows($user, ReleaseCoverageService::MANAGE, $order);
    }
}
