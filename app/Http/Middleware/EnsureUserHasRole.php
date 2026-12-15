<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `role:doctor` or `role:doctor,nurse` (any of). For role-specific screens
 * such as dashboards only: protect actions with `can:module.action` instead.
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isActive() || array_intersect($roles, $user->loginRoles()) === []) {
            abort(403);
        }

        return $next($request);
    }
}
