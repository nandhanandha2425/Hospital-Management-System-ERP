<?php

namespace App\Http\Controllers\Pharmacy;

use App\Models\MedicineBatch;
use App\Services\Opd\OpdClock;
use App\Services\Pharmacy\StockReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Batches with stock that are already expired or expire within 30, 31-60 and 61-90 days. */
class StockExpiryController
{
    public function index(Request $request, StockReport $report, OpdClock $clock): Response
    {
        Gate::authorize('viewAny', MedicineBatch::class);
        $today = CarbonImmutable::parse($clock->today(), 'UTC');
        $with = ['medicine:id,name,strength'];

        $row = fn (MedicineBatch $b) => [
            'id' => $b->id,
            'medicine' => $b->medicine?->name,
            'strength' => $b->medicine?->strength,
            'batch_no' => $b->batch_no,
            'expiry_date' => $b->expiry_date->toDateString(),
            'days_left' => (int) $today->diffInDays(CarbonImmutable::parse($b->expiry_date->toDateString(), 'UTC'), false),
            'quantity_on_hand' => $b->quantity_on_hand,
            'unit_price_paise' => $b->unit_price_paise,
            'is_active' => $b->is_active,
        ];

        $expiring = $report->expiringBatches(90)->with($with)->get()->map($row);

        return Inertia::render('hms/pharmacy/ExpiryReport', [
            'today' => $clock->today(),
            'expired' => $report->expiredBatches()->with($with)->get()->map($row)->values(),
            'within30' => $expiring->filter(fn ($r) => $r['days_left'] <= 30)->values(),
            'within60' => $expiring->filter(fn ($r) => $r['days_left'] > 30 && $r['days_left'] <= 60)->values(),
            'within90' => $expiring->filter(fn ($r) => $r['days_left'] > 60)->values(),
            'canWriteOff' => $request->user()->can('pharmacy.stock.adjust'),
            'notice' => $request->query('done') === 'written_off' ? 'Batch written off.' : null,
        ]);
    }
}
