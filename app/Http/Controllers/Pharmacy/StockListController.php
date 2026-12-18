<?php

namespace App\Http\Controllers\Pharmacy;

use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Services\Pharmacy\StockReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Stock list (medicines with unexpired on-hand and a low-stock flag) and the medicine typeahead used by the receive form. */
class StockListController
{
    public function index(Request $request, StockReport $report): Response
    {
        Gate::authorize('viewAny', MedicineBatch::class);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'low' => ['nullable', 'boolean'],
        ]);
        $threshold = $report->threshold();

        $medicines = $report->medicines($data['q'] ?? null, (bool) ($data['low'] ?? false))
            ->through(fn (Medicine $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'generic_name' => $m->generic_name,
                'strength' => $m->strength,
                'form' => $m->form,
                'on_hand' => (int) $m->getAttribute('on_hand'),
                'stocked' => (int) $m->getAttribute('batch_count') > 0,
                'low' => (int) $m->getAttribute('batch_count') > 0 && (int) $m->getAttribute('on_hand') < $threshold,
            ]);

        return Inertia::render('hms/pharmacy/StockList', [
            'medicines' => $medicines,
            'filters' => ['q' => $data['q'] ?? '', 'low' => (bool) ($data['low'] ?? false)],
            'threshold' => $threshold,
            'can' => [
                'receive' => $request->user()->can('receive', MedicineBatch::class),
                'adjust' => $request->user()->can('pharmacy.stock.adjust'),
            ],
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        Gate::authorize('receive', MedicineBatch::class);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '';
        $like = '%'.addcslashes(trim($q), '\\%_').'%';

        return response()->json(Medicine::query()->where('is_active', true)
            ->where(fn ($query) => $query->where('name', 'like', $like)->orWhere('generic_name', 'like', $like))
            ->orderBy('name')->orderBy('id')->limit(20)->get(['id', 'name', 'generic_name', 'strength', 'form']));
    }
}
