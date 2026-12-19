<?php

namespace App\Services\PatientPortal;

use App\Models\PatientAccount;
use Illuminate\Auth\Events\Login;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Patient portal sign-in state, kept apart from staff sessions.
 *
 * - One identity per browser session: a patient sign-in ends a staff session
 *   and a staff sign-in ends a patient session.
 * - The mobile number being verified lives in the session only, never in a URL.
 * - Signed-in pages are encrypted in the browser history (EnsurePatientSignedIn),
 *   and every change of identity clears that history, so on a shared phone the
 *   Back button cannot show the previous person's pages.
 */
final class PortalSession
{
    public const GUARD = 'patient';

    public const PENDING_MOBILE = 'patient_portal.pending_mobile';

    public const VERIFIED_MOBILE = 'patient_portal.verified_mobile';

    public const VERIFIED_AT = 'patient_portal.verified_at';

    public const INTENDED = 'patient_portal.intended';

    /** A verified mobile may finish sign-up within this many minutes. */
    public const SIGN_UP_WINDOW_MINUTES = 30;

    public static function account(): ?PatientAccount
    {
        $account = Auth::guard(self::GUARD)->user();

        return $account instanceof PatientAccount ? $account : null;
    }

    public function login(Request $request, PatientAccount $account): void
    {
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }

        $request->session()->forget([self::PENDING_MOBILE, self::VERIFIED_MOBILE, self::VERIFIED_AT]);

        Auth::guard(self::GUARD)->login($account);
        $request->session()->regenerate();
        Inertia::clearHistory();

        $account->forceFill(['last_login_at' => now()])->save();
    }

    public function logout(Request $request): void
    {
        Auth::guard(self::GUARD)->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory(); // after invalidate(), so the flag lands in the new session
    }

    /** Where to go after sign-in: the patient page they asked for, else the dashboard. */
    public function intendedUrl(Request $request): string
    {
        $intended = $request->session()->pull(self::INTENDED);
        $home = route('patient.dashboard');

        return is_string($intended) && str_starts_with($intended, url('/patient')) ? $intended : $home;
    }

    /** The mobile verified by code in this session for sign-up, if still fresh. */
    public function verifiedMobile(Request $request): ?string
    {
        $mobile = $request->session()->get(self::VERIFIED_MOBILE);
        $at = (int) $request->session()->get(self::VERIFIED_AT, 0);

        if (! is_string($mobile) || $at < now()->subMinutes(self::SIGN_UP_WINDOW_MINUTES)->getTimestamp()) {
            return null;
        }

        return $mobile;
    }

    /** Staff sign-in ends any patient session in the same browser. */
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, function (Login $event): void {
            if ($event->guard !== self::GUARD && Auth::guard(self::GUARD)->check()) {
                Auth::guard(self::GUARD)->logout();
                Inertia::clearHistory();
            }
        });
    }
}
