<?php

namespace App\Http\Controllers\Vitals;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vitals\StoreVitalsRequest;
use App\Http\Requests\Vitals\UpdateVitalsRequest;
use App\Models\Encounter;
use App\Models\Vital;
use App\Services\Consultations\ClinicalPresenter;
use App\Services\Vitals\VitalsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

class VitalsController extends Controller
{
    public function __construct(private readonly VitalsService $vitals) {}

    public function store(StoreVitalsRequest $request, Encounter $encounter): JsonResponse|RedirectResponse
    {
        $vital = $this->vitals->record($encounter, $request->validated(), $request->user());

        return $this->respond($request, $vital, 201);
    }

    public function update(UpdateVitalsRequest $request, Vital $vital): JsonResponse|RedirectResponse
    {
        $corrected = $this->vitals->correct($vital, $request->validated(), $request->user());

        return $this->respond($request, $corrected, 200);
    }

    private function respond(StoreVitalsRequest|UpdateVitalsRequest $request, Vital $vital, int $status): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            $vital->load('recorder.roles');

            return response()->json(['vital' => ClinicalPresenter::vital($vital, $request->user())], $status);
        }

        return back();
    }
}
