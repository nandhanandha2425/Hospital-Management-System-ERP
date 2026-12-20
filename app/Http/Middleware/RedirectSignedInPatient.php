<?php

namespace App\Http\Middleware;

use App\Services\PatientPortal\PortalSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Sign-in pages send an already signed-in patient to their dashboard. */
class RedirectSignedInPatient
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = PortalSession::account();

        if ($account !== null && $account->isActive()) {
            return redirect()->route('patient.dashboard');
        }

        return $next($request);
    }
}
