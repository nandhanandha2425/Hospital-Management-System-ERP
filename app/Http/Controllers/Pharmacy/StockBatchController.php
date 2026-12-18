<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Requests\Pharmacy\AdjustStockRequest;
use App\Http\Requests\Pharmacy\WriteOffRequest;
use App\Models\MedicineBatch;
use App\Models\StockMovement;
use App\Services\Opd\OpdClock;
use App\Services\Pharmacy\StockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StockBatchController
{
    private const NOTICES = [
        'received' => 'Batch received and added to stock.',
        'adjusted' => 'Stock adjusted.',
        'written_off' => 'Batch written off.',
    ];

    public function show(Request $request, MedicineBatch $batch, OpdClock $clock): Response
    {
        Gate::authorize('view', $batch);
        $batch->load(['medicine:id,name,generic_name,strength,form', 'receiver:id,name']);

        $ledger = StockMovement::query()->where('medicine_batch_id', $batch->id)
            ->with('user:id,name')->orderByDesc('id')->paginate(50)
            ->through(fn (StockMovement $m) => [
                'id' => $m->id,
                'type' => $m->type->value,
                'quantity' => $m->quantity,
                'balance_after' => $m->balance_after,
                'reason' => $m->reason,
                'by' => $m->user?->name,
                'occurred_at' => $m->occurred_at->toIso8601String(),
            ]);

        $expiry = $batch->expiry_date->toDateString();

        return Inertia::render('hms/pharmacy/BatchDetail', [
            'batch' => [
                'id' => $batch->id,
                'medicine' => $batch->medicine?->only(['id', 'name', 'generic_name', 'strength', 'form']),
                'batch_no' => $batch->batch_no,
                'expiry_date' => $expiry,
                'expired' => $expiry <= $clock->today(),
                'unit_price_paise' => $batch->unit_price_paise,
                'received_quantity' => $batch->received_quantity,
                'quantity_on_hand' => $batch->quantity_on_hand,
                'supplier_name' => $batch->supplier_name,
                'received_at' => $batch->received_at->toIso8601String(),
                'received_by' => $batch->receiver?->name,
                'is_active' => $batch->is_active,
            ],
            'ledger' => $ledger,
            'canAdjust' => $request->user()->can('adjust', $batch),
            'notice' => self::NOTICES[$request->query('done')] ?? null,
        ]);
    }

    public function adjust(AdjustStockRequest $request, MedicineBatch $batch, StockService $stock): RedirectResponse
    {
        Gate::authorize('adjust', $batch);
        if (! $batch->is_active) {
            throw ValidationException::withMessages(['delta' => 'This batch is written off or inactive and cannot be adjusted.']);
        }

        $stock->adjust($request->user(), $batch, (int) $request->validated('delta'), $request->validated('reason'));

        return to_route('pharmacy.stock.batch', ['batch' => $batch->id, 'done' => 'adjusted']);
    }

    public function writeOff(WriteOffRequest $request, MedicineBatch $batch, StockService $stock): RedirectResponse
    {
        Gate::authorize('adjust', $batch);
        if ($batch->quantity_on_hand < 1) {
            throw ValidationException::withMessages(['reason' => 'This batch has no stock left to write off.']);
        }

        $stock->writeOff($request->user(), $batch, $request->validated('reason'));

        return $request->input('return') === 'expiry'
            ? to_route('pharmacy.stock.expiry', ['done' => 'written_off'])
            : to_route('pharmacy.stock.batch', ['batch' => $batch->id, 'done' => 'written_off']);
    }
}
