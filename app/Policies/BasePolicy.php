<?php

namespace App\Policies;

use App\Models\User;
use App\Services\Rbac\Approvals;
use Illuminate\Database\Eloquent\Model;

/**
 * Base for module policies. A user may act on a record only when they hold
 * the permission AND the record is in one of their branches:
 *
 *   class PatientPolicy extends BasePolicy
 *   {
 *       public function view(User $user, Patient $patient): bool
 *       {
 *           return $this->allows($user, 'patients.view', $patient);
 *       }
 *
 *       public function create(User $user): bool
 *       {
 *           return $this->allows($user, 'patients.create');
 *       }
 *   }
 *
 * Deactivated users hold no permissions, so every check fails for them.
 */
abstract class BasePolicy
{
    /** Permission check, plus a branch check when a record is given. */
    protected function allows(User $user, string $permission, ?Model $record = null): bool
    {
        if (! $user->hasPermission($permission)) {
            return false;
        }

        return $record === null || $this->inBranch($user, $record);
    }

    /** True when the record's branch_id is one of the user's active branches. */
    protected function inBranch(User $user, Model $record): bool
    {
        $branchId = $record->getAttribute('branch_id');

        return is_numeric($branchId) && $user->belongsToBranch((int) $branchId);
    }

    protected function canApproveLabResult(User $user, ?int $enteredById): bool
    {
        return Approvals::canApproveLabResult($user, $enteredById);
    }

    protected function canApproveRefund(User $user, ?int $requestedById): bool
    {
        return Approvals::canApproveRefund($user, $requestedById);
    }
}
