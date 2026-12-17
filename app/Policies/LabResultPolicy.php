<?php

namespace App\Policies;

use App\Models\Encounter;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\User;

/**
 * Lab results (docs/lab-results.md). Item-level abilities are called with the
 * class as first argument, e.g. `$user->can('enter', [LabResult::class, $item])`,
 * so the lab-orders workstream keeps LabOrderItemPolicy to itself.
 *
 * These are pre-checks for the HTTP layer; ResultService re-checks state and
 * the entrant/approver rule on locked rows.
 */
class LabResultPolicy extends BasePolicy
{
    public function enter(User $user, LabOrderItem $item): bool
    {
        return $this->allows($user, 'lab.results.enter', $item);
    }

    public function amend(User $user, LabOrderItem $item): bool
    {
        return $this->allows($user, 'lab.results.enter', $item);
    }

    /** Approver holds the permission, is in the branch, and did NOT enter the result. */
    public function approve(User $user, LabResult $result): bool
    {
        return $this->allows($user, 'lab.results.approve', $result)
            && $this->canApproveLabResult($user, (int) $result->entered_by);
    }

    public function return(User $user, LabResult $result): bool
    {
        return $this->approve($user, $result);
    }

    public function viewEntryQueue(User $user): bool
    {
        return $this->allows($user, 'lab.results.enter');
    }

    public function viewApprovalQueue(User $user): bool
    {
        return $this->allows($user, 'lab.results.approve');
    }

    public function viewForEncounter(User $user, Encounter $encounter): bool
    {
        return $this->allows($user, 'lab.results.view', $encounter);
    }

    public function viewItem(User $user, LabOrderItem $item): bool
    {
        return $this->allows($user, 'lab.results.view', $item);
    }
}
