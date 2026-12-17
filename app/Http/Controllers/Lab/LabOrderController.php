<?php

namespace App\Http\Controllers\Lab;

use App\Enums\LabItemStatus;
use App\Http\Requests\Lab\SampleReasonRequest;
use App\Http\Requests\Lab\StoreLabOrderRequest;
use App\Models\Encounter;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use App\Services\Lab\LabOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class LabOrderController
{
    public function index(Request $request, Encounter $encounter): JsonResponse
    {
        Gate::authorize('forEncounter', [LabOrder::class, $encounter]);
        $columns = $request->user()->can('consultations.view') ? ['id', 'priority', 'clinical_note'] : ['id', 'priority'];
        $orders = LabOrder::where('encounter_id', $encounter->id)
            ->with('items:id,lab_order_id,test_code,test_name,specimen,status,accession_no')
            ->latest('id')
            ->get($columns)
            ->map(function (LabOrder $order) {
                $active = $order->items->reject(fn (LabOrderItem $item) => $item->status === LabItemStatus::Cancelled);
                $status = match (true) {
                    $active->isEmpty() => 'cancelled',
                    $active->every(fn (LabOrderItem $item) => $item->status === LabItemStatus::Approved) => 'completed',
                    default => 'open',
                };

                return [...$order->toArray(), 'status' => $status];
            });

        return response()->json(['orders' => $orders, 'can_cancel' => $request->user()->can('lab.orders.cancel')]);
    }

    public function search(Request $request, Encounter $encounter): JsonResponse
    {
        Gate::authorize('order', [LabOrder::class, $encounter]);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '';

        return response()->json(LabTest::where('branch_id', $encounter->branch_id)->where('is_active', true)
            ->where(fn ($query) => $query->where('code', 'like', $q.'%')->orWhere('name', 'like', '%'.$q.'%'))
            ->orderBy('name')->orderBy('id')->limit(20)->get(['id', 'code', 'name', 'specimen']));
    }

    public function store(StoreLabOrderRequest $request, Encounter $encounter, LabOrderService $service): JsonResponse
    {
        $order = $service->create($request->user(), $encounter, $request->validated());

        return response()->json(['id' => $order->id], 201);
    }

    public function cancel(SampleReasonRequest $request, LabOrderItem $item, LabOrderService $service): Response
    {
        $service->cancel($request->user(), $item, $request->validated('reason'));

        return response()->noContent();
    }
}
