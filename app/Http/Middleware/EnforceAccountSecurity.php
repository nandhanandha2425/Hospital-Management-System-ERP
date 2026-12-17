<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates every signed-in request until account security steps are done:
 *
 *  1. A user with a temporary password must set their own first (must_change_password).
 *  2. Doctor, billing and admin accounts must enrol in two-factor, then pass the
 *     challenge once per session.
 *
 * Only the pages needed to finish those steps (and logout) are reachable meanwhile.
 * Runs in the web group, so it covers every route without opting in per route.
 */
class EnforceAccountSecurity
{
    /** Session key holding the id of the user who passed the 2FA challenge. */
    public const SESSION_KEY = 'two_factor_passed';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $route = (string) $request->route()?->getName();

        if ($user->must_change_password) {
            if (in_array($route, ['password.edit', 'password.update', 'logout'], true)) {
                return $next($request);
            }

            return $this->block($request, route('password.edit'), 'You must set a new password before continuing.');
        }

        if (TwoFactorService::enforced() && $user->requiresTwoFactor()) {
            if (str_starts_with($route, 'two-factor.') || $route === 'logout') {
                return $next($request);
            }

            if (! $user->hasTwoFactorEnabled()) {
                return $this->block($request, route('two-factor.setup'), 'Set up two-factor authentication to continue.');
            }

            if ($request->session()->get(self::SESSION_KEY) !== $user->getKey()) {
                return $this->block($request, route('two-factor.challenge'), null);
            }
        }

        return $next($request);
    }

    private function block(Request $request, string $to, ?string $message): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            abort(403, $message ?? 'Two-factor verification is required.');
        }

        $redirect = redirect($to);

        return $message === null ? $redirect : $redirect->with('status', $message);
    }
}
