<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Dispensing;
use App\Services\Pharmacy\DispensePages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DispensingSlipController extends Controller
{
    /** Printable dispensing slip. Audited as `pharmacy.dispensing.viewed`. */
    public function show(Request $request, Dispensing $dispensing, DispensePages $pages): Response
    {
        Gate::authorize('view', $dispensing);

        return Inertia::render('hms/pharmacy/DispensingSlip', [
            ...$pages->slip($dispensing),
            'notice' => $request->session()->get('status'),
        ]);
    }
}
