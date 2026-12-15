<?php

namespace App\Policies;

use App\Models\Encounter;
use App\Models\User;

/**
 * OPD queue rules on top of the permission + branch checks of BasePolicy.
 * Discovered by Laravel's policy naming convention (App\Models\Encounter ->
 * App\Policies\EncounterPolicy); no manual registration needed.
 *
 * A user who is a doctor and cannot manage the queue is restricted to their
 * OWN queue everywhere (page, polling JSON, desk), whatever ids they pass.
 */
class EncounterPolicy extends BasePolicy
{
    public static function restrictedToOwnQueue(User $user): bool
    {
        return $user->hasRole('doctor') && ! $user->hasPermission('queue.manage');
    }

    public function view(User $user, Encounter $encounter): bool
    {
        if (! $this->allows($user, 'queue.view', $encounter)) {
            return false;
        }

        return ! self::restrictedToOwnQueue($user) || (int) $encounter->doctor_id === (int) $user->getKey();
    }

    /** All doctors' queues (the OPD desk). */
    public function viewAllQueues(User $user): bool
    {
        return $this->allows($user, 'queue.view') && ! self::restrictedToOwnQueue($user);
    }

    /** One doctor's queue: yourself, or anyone at your branches when not restricted. */
    public function viewQueueOf(User $user, User $doctor): bool
    {
        if (! $this->allows($user, 'queue.view')) {
            return false;
        }
        if ((int) $doctor->getKey() === (int) $user->getKey()) {
            return true;
        }

        return ! self::restrictedToOwnQueue($user)
            && $doctor->hasRole('doctor')
            && array_intersect($doctor->branchIds(), $user->branchIds()) !== [];
    }

    /** Only the treating doctor calls their own patient in. */
    public function callIn(User $user, Encounter $encounter): bool
    {
        return $this->allows($user, 'consultations.create', $encounter)
            && (int) $encounter->doctor_id === (int) $user->getKey();
    }

    public function reorder(User $user, Encounter $encounter): bool
    {
        return $this->allows($user, 'queue.manage', $encounter);
    }

    public function cancel(User $user, Encounter $encounter): bool
    {
        return $this->allows($user, 'queue.manage', $encounter);
    }
}
