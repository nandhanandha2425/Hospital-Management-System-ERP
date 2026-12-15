<?php

namespace App\Http\Controllers\Consultations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Consultations\PastVisitsRequest;
use App\Models\Patient;
use App\Services\Consultations\PastVisits;
use Illuminate\Http\JsonResponse;

class PastVisitsController extends Controller
{
    /**
     * POST (not GET) so a break-glass reason never lands in a URL or access log.
     * Doctors who have not treated the patient must supply `reason`.
     */
    public function __invoke(PastVisitsRequest $request, Patient $patient, PastVisits $pastVisits): JsonResponse
    {
        return response()->json([
            'visits' => $pastVisits->lookup($patient, $request->user(), $request->validated('reason')),
        ]);
    }
}
