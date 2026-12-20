<?php

namespace App\Policies;

use App\Models\Encounter;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\User;
use App\Services\Lab\ResultService;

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

    /**
     * Release to the patient portal: the treating doctor of that order, in the
     * branch. The result's state (approved, no correction waiting) is checked
     * by ResultService on the locked rows and answers 409, not 403.
     */
    public function release(User $user, LabResult $result): bool
    {
        if (! $this->allows($user, 'lab.results.release', $result)) {
            return false;
        }

        $orderId = LabOrderItem::acrossBranches()->whereKey($result->lab_order_item_id)->value('lab_order_id');
        $order = $orderId !== null ? LabOrder::acrossBranches()->find($orderId) : null;

        return $order !== null && ResultService::isTreatingDoctor($user, $order);
    }

    /** The doctor's results inbox (results of their own patients). */
    public function viewReleaseInbox(User $user): bool
    {
        return $this->allows($user, 'lab.results.release') && $user->hasRole('doctor');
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
