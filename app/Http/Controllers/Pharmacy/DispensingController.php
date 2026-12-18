<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\DispenseRequest;
use App\Http\Requests\Pharmacy\MapItemRequest;
use App\Models\Dispensing;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Services\Pharmacy\DispensePages;
use App\Services\Pharmacy\DispensingService;
use App\Services\Pharmacy\QuantityCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DispensingController extends Controller
{
    /** The dispense form: lines, remaining quantities, stock and the FEFO batches. Audited as `prescription.viewed`. */
    public function show(Prescription $prescription, DispensePages $pages): Response
    {
        Gate::authorize('prepare', [Dispensing::class, $prescription]);

        return Inertia::render('hms/pharmacy/DispenseForm', [
            ...$pages->prescription($prescription),
            'nearExpiryDays' => DispensePages::NEAR_EXPIRY_DAYS,
            'maxQuantity' => QuantityCalculator::MAX,
        ]);
    }

    public function store(DispenseRequest $request, Prescription $prescription, DispensingService $service): RedirectResponse
    {
        Gate::authorize('dispense', [Dispensing::class, $prescription]);
        $dispensing = $service->dispense($request->user(), $prescription, $request->validated('items'), $request->validated('idempotency_key'));

        return to_route('pharmacy.dispensings.show', $dispensing)->with('status', 'Medicines dispensed.');
    }

    public function mapItem(MapItemRequest $request, PrescriptionItem $prescriptionItem, DispensingService $service): RedirectResponse
    {
        $prescription = Prescription::query()->findOrFail($prescriptionItem->prescription_id);
        Gate::authorize('dispense', [Dispensing::class, $prescription]);
        $medicine = Medicine::query()->findOrFail($request->validated('medicine_id'));
        $service->mapItem($request->user(), $prescriptionItem, $medicine);

        return to_route('pharmacy.prescriptions.show', $prescription)->with('status', 'Line mapped to the catalogue medicine.');
    }
}
