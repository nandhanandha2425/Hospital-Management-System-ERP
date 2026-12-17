<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceAccountSecurity;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Two-factor enrolment and login challenge. Every outcome is audited; codes and
 * secrets are never logged.
 */
class TwoFactorController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function setup(Request $request): Response|RedirectResponse
    {
        $user = $this->user($request);

        if ($user->hasTwoFactorEnabled()) {
            return redirect()->route('home.redirect');
        }

        // Keep the same pending secret while the page is reloaded, so a scanned QR stays valid.
        $secret = $user->two_factor_secret ?? $this->twoFactor->beginEnrolment($user);
        $url = $this->twoFactor->otpauthUrl($user, $secret);

        return Inertia::render('auth/TwoFactorSetup', [
            'qrSvg' => $this->twoFactor->qrSvg($url),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function confirm(Request $request): Response|RedirectResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);

        $this->hit($user);

        $codes = $this->twoFactor->confirmEnrolment($user, $data['code']);

        if ($codes === null) {
            audit('auth.two_factor_enrol_failed', $user);

            throw ValidationException::withMessages(['code' => 'That code is not valid. Check your authenticator app and try again.']);
        }

        RateLimiter::clear($this->key($user));
        $request->session()->put(EnforceAccountSecurity::SESSION_KEY, $user->getKey());
        $request->session()->regenerate();

        audit('auth.two_factor_enabled', $user);

        // Rendered directly (not redirect + flash) so the codes never touch the session store.
        return Inertia::render('auth/TwoFactorRecoveryCodes', ['codes' => $codes]);
    }

    public function challenge(Request $request): Response|RedirectResponse
    {
        $user = $this->user($request);

        if (! $user->hasTwoFactorEnabled()) {
            return redirect()->route('two-factor.setup');
        }

        if ($request->session()->get(EnforceAccountSecurity::SESSION_KEY) === $user->getKey()) {
            return redirect()->route('home.redirect');
        }

        return Inertia::render('auth/TwoFactorChallenge');
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:12', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:16', 'required_without:code'],
        ]);

        $this->hit($user);

        $usedRecovery = false;
        $ok = false;

        if (! empty($data['code'])) {
            $ok = $this->twoFactor->verify($user, $data['code']);
        } elseif (! empty($data['recovery_code'])) {
            $ok = $usedRecovery = $this->twoFactor->useRecoveryCode($user, $data['recovery_code']);
        }

        if (! $ok) {
            audit('auth.two_factor_failed', $user);

            throw ValidationException::withMessages([
                empty($data['code']) ? 'recovery_code' : 'code' => 'That code is not valid.',
            ]);
        }

        RateLimiter::clear($this->key($user));
        $request->session()->put(EnforceAccountSecurity::SESSION_KEY, $user->getKey());
        $request->session()->regenerate();

        audit($usedRecovery ? 'auth.recovery_code_used' : 'auth.two_factor_passed', $user, metadata: $usedRecovery
            ? ['recovery_codes_left' => $this->twoFactor->recoveryCodesLeft($user)]
            : []);

        return redirect()->intended(route('home.redirect'));
    }

    private function hit(User $user): void
    {
        $key = $this->key($user);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            audit('auth.two_factor_locked', $user);

            throw ValidationException::withMessages([
                'code' => 'Too many attempts. Wait '.RateLimiter::availableIn($key).' seconds and try again.',
            ]);
        }

        RateLimiter::hit($key, 60);
    }

    private function key(User $user): string
    {
        return 'two-factor:'.$user->getKey();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
