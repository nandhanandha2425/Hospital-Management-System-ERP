<?php

namespace App\Http\Controllers\Lab;

use App\Enums\LabResultStatus;
use App\Http\Controllers\Controller;
use App\Models\LabOrder;
use App\Models\User;
use App\Services\Lab\ReleaseCoverageService;
use App\Services\Scheduling\DoctorDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ResultCoverageController extends Controller
{
    public function index(Request $request, DoctorDirectory $doctors): Response
    {
        $filters = $request->validate(['order_id' => ['nullable', 'integer', 'min:1']]);
        $orderId = $filters['order_id'] ?? null;

        $waiting = fn (Builder $results) => $results
            ->where('status', LabResultStatus::Approved->value)
            ->whereNull('released_at');

        $orders = LabOrder::query()
            ->with(['branch:id,code', 'patient:id,uhid', 'orderer:id,name', 'releaseCoveringDoctor:id,name', 'encounter:id,doctor_id'])
            ->when($orderId, fn (Builder $query) => $query->whereKey($orderId), fn (Builder $query) => $query
                ->where(fn (Builder $pending) => $pending
                    ->where('release_coverage_until', '>', now())
                    ->orWhereHas('items.results', $waiting)))
            ->latest('id')
            ->limit(50)
            ->get();

        $available = $doctors->query($orders->pluck('branch_id')->unique()->values()->all())
            ->with(['branches', 'roles'])
            ->whereKeyNot($request->user()->getKey())
            ->orderBy('name')
            ->get()
            ->filter(fn (User $doctor) => $doctor->hasPermission('lab.results.release'));

        return Inertia::render('hms/admin/LabReleaseCoverage', [
            'order_id' => $orderId === null ? '' : (string) $orderId,
            'notice' => $request->session()->get('coverage_notice'),
            'orders' => $orders->map(fn (LabOrder $order) => [
                'id' => (string) $order->id,
                'branch' => $order->branch->code,
                'uhid' => $order->patient?->uhid,
                'ordered_by' => $order->orderer?->name,
                'covering_doctor' => $order->releaseCoveringDoctor?->name,
                'coverage_until' => $order->release_coverage_until?->toIso8601String(),
                'active' => $order->release_coverage_until?->isFuture() ?? false,
                'update_url' => route('lab.results.coverage.update', $order, false),
                'doctors' => $available->filter(fn (User $doctor) => $doctor->belongsToBranch((int) $order->branch_id)
                    && $doctor->id !== $order->ordered_by && $doctor->id !== $order->encounter?->doctor_id)
                    ->map(fn (User $doctor) => ['id' => (string) $doctor->id, 'name' => $doctor->name])->values(),
            ]),
        ]);
    }

    public function update(Request $request, LabOrder $order, ReleaseCoverageService $coverage): RedirectResponse
    {
        $request->validate(['doctor_id' => ['required', 'integer', 'min:1']]);
        $coverage->change($order, $request->user(), $request->integer('doctor_id'));

        return back()->with('coverage_notice', 'Lab release coverage assigned for 24 hours.');
    }

    public function destroy(Request $request, LabOrder $order, ReleaseCoverageService $coverage): RedirectResponse
    {
        $coverage->change($order, $request->user(), null);

        return back()->with('coverage_notice', 'Lab release coverage revoked.');
    }
}
