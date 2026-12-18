<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Requests\Pharmacy\ReceiveBatchRequest;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Services\Opd\OpdClock;
use App\Services\Pharmacy\RupeesToPaise;
use App\Services\Pharmacy\StockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class StockReceiveController
{
    public function create(OpdClock $clock): Response
    {
        Gate::authorize('receive', MedicineBatch::class);

        return Inertia::render('hms/pharmacy/ReceiveBatch', ['today' => $clock->today()]);
    }

    public function store(ReceiveBatchRequest $request, StockService $stock): RedirectResponse
    {
        Gate::authorize('receive', MedicineBatch::class);
        $data = $request->validated();
        // Branch-scoped lookup: a medicine of another branch is a 404.
        $medicine = Medicine::query()->where('is_active', true)->findOrFail($data['medicine_id']);

        $batch = $stock->receive($request->user(), $medicine, [
            'batch_no' => $data['batch_no'],
            'expiry_date' => $data['expiry_date'],
            'unit_price_paise' => RupeesToPaise::convert($data['unit_price']),
            'quantity' => (int) $data['quantity'],
            'supplier_name' => $data['supplier_name'] ?? null,
        ]);

        return to_route('pharmacy.stock.batch', ['batch' => $batch->id, 'done' => 'received']);
    }
}
