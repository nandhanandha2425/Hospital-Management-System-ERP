<?php

namespace App\Services\Rbac;

use App\Models\User;

/**
 * Segregation-of-duties checks (DECISIONS.md: Lab, Refunds). Both fail closed:
 * no permission, an unknown author (null) or the same user all return false.
 */
final class Approvals
{
    public static function canApproveLabResult(?User $user, ?int $enteredById): bool
    {
        return self::canApprove($user, 'lab.results.approve', $enteredById);
    }

    public static function canApproveRefund(?User $user, ?int $requestedById): bool
    {
        return self::canApprove($user, 'billing.refunds.approve', $requestedById);
    }

    private static function canApprove(?User $user, string $permission, ?int $authorId): bool
    {
        return $user !== null
            && $authorId !== null
            && $user->hasPermission($permission)
            && (int) $user->getKey() !== $authorId;
    }
}
