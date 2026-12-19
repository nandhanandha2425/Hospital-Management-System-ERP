<?php

namespace App\Http\Controllers\Inpatient;

use App\Http\Controllers\Controller;
use App\Services\Inpatient\WardPresenter;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /ward  (ipd.view)  The one ward screen: free beds, occupied beds and
 * admitted patients. The view is audited (it lists patients).
 */
class WardController extends Controller
{
    public function __invoke(Request $request, WardPresenter $presenter): Response
    {
        $user = $request->user();

        return Inertia::render('hms/inpatient/Ward', $presenter->board() + [
            'can' => [
                'admit' => $user->hasPermission('ipd.admit'),
                'transfer' => $user->hasPermission('ipd.transfer'),
                'discharge' => $user->hasPermission('ipd.discharge'),
            ],
            'notice' => $request->session()->get('success'),
        ]);
    }
}
