<?php

namespace App\Services\Rbac;

use App\Models\User;

/**
 * Where a user lands after login:
 * - one login role with a dashboard -> that dashboard (dashboard.reception|doctor|nurse|admin);
 * - one login role without one yet (lab, pharmacy, billing) or no role -> generic `dashboard`;
 * - several login roles -> the role switcher (`home.roles`).
 */
class HomeRedirector
{
    public function __construct(private readonly PermissionRegistry $registry) {}

    public function routeNameFor(User $user): string
    {
        $roles = $user->loginRoles();

        if (count($roles) > 1) {
            return 'home.roles';
        }

        return $this->routeNameForRole($roles[0] ?? null);
    }

    public function routeNameForRole(?string $role): string
    {
        return ($role !== null ? $this->registry->home($role) : null) ?? 'dashboard';
    }

    public function pathFor(User $user): string
    {
        return route($this->routeNameFor($user), absolute: false);
    }
}
