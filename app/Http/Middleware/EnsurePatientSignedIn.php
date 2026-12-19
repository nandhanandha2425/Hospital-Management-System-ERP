<?php

namespace App\Http\Middleware;

use App\Services\PatientPortal\PortalSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Patient portal pages: a signed-in, active patient account, and no staff
 * session alongside it. Guests go to the patient sign-in page (never the staff login).
 *
 * Signed-in pages and documents are never stored by the browser or a proxy
 * (Cache-Control: no-store), and Inertia encrypts them in the browser history;
 * PortalSession clears that history on every sign-in and sign-out.
 */
class EnsurePatientSignedIn
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = PortalSession::account();

        if ($account !== null && (! $account->isActive() || Auth::guard('web')->check())) {
            app(PortalSession::class)->logout($request);

            return redirect()->route('patient.sign-in')->with('status', $account->isActive()
                ? 'Please sign in again.'
                : 'Your online account is paused. Please call or visit Reception.');
        }

        if ($account === null) {
            if ($request->isMethod('GET') && ! $request->expectsJson()) {
                $request->session()->put(PortalSession::INTENDED, $request->fullUrl());
            }

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => 'Please sign in.'], 401)
                : redirect()->route('patient.sign-in');
        }

        Inertia::encryptHistory();

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
