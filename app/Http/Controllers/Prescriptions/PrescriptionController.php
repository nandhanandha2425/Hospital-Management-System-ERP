<?php

namespace App\Http\Controllers\Prescriptions;

use App\Http\Controllers\Controller;
use App\Http\Requests\Prescriptions\CancelPrescriptionRequest;
use App\Http\Requests\Prescriptions\SavePrescriptionRequest;
use App\Models\Encounter;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Services\Prescriptions\PrescriptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PrescriptionController extends Controller
{
    public function index(Encounter $encounter)
    {
        return response()->json(['prescriptions' => Prescription::query()->where('encounter_id', $encounter->id)->with('items')->latest()->get()]);
    }

    public function store(SavePrescriptionRequest $request, Encounter $encounter, PrescriptionService $service)
    {
        return response()->json($service->create($encounter, $request->user(), $request->validated()), 201);
    }

    public function update(SavePrescriptionRequest $request, Prescription $prescription, PrescriptionService $service)
    {
        Gate::authorize('update', $prescription);

        return response()->json($service->update($prescription, $request->user(), $request->validated()));
    }

    public function sign(Request $request, Prescription $prescription, PrescriptionService $service)
    {
        Gate::authorize('update', $prescription);

        return response()->json($service->sign($prescription, $request->user()));
    }

    public function cancel(CancelPrescriptionRequest $request, Prescription $prescription, PrescriptionService $service)
    {
        Gate::authorize('cancel', $prescription);

        return response()->json($service->cancel($prescription, $request->user(), $request->validated('reason')));
    }

    public function search(Request $request)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:150']]);
        $query = trim($data['q'] ?? '');

        return response()->json(['medicines' => Medicine::query()->where('is_active', true)->where(function ($q) use ($query) {
            $q->where('name', 'like', '%'.$query.'%')->orWhere('generic_name', 'like', '%'.$query.'%');
        })->orderBy('name')->limit(15)->get(['id', 'name', 'strength', 'form'])]);
    }

    public function print(Prescription $prescription)
    {
        Gate::authorize('view', $prescription);

        return view('prescriptions.print', ['prescription' => $prescription->load(['items', 'patient', 'doctor', 'branch'])]);
    }
}
