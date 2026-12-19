<?php

namespace App\Services\Lab;

use App\Enums\ConsultationStatus;
use App\Enums\LabItemStatus;
use App\Models\Encounter;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class LabOrderService
{
    public function create(User $doctor, Encounter $encounter, array $data): LabOrder
    {
        Gate::forUser($doctor)->authorize('order', [LabOrder::class, $encounter]);
        $testCount = count($data['test_ids']);
        if ($testCount < 1 || $testCount > 30 || count(array_unique($data['test_ids'])) !== $testCount) {
            throw ValidationException::withMessages(['test_ids' => 'Choose between 1 and 30 distinct tests.']);
        }

        return DB::transaction(function () use ($doctor, $encounter, $data) {
            $consultation = $encounter->consultation()->lockForUpdate()->first();
            if ($consultation?->status !== ConsultationStatus::Draft) {
                throw ValidationException::withMessages(['encounter' => 'A draft consultation is required.']);
            }
            $tests = LabTest::query()->where('branch_id', $encounter->branch_id)->whereKey($data['test_ids'])->orderBy('id')->lockForUpdate()->get();
            abort_if($tests->count() !== count($data['test_ids']), 404);
            if ($tests->contains('is_active', false)) {
                throw ValidationException::withMessages(['test_ids' => 'Select only active tests.']);
            }
            // A repeated click, or a test already on its way: never order (and bill) the same test twice for one visit.
            // A test whose result is already approved, or that was cancelled, can be ordered again.
            $pending = LabOrderItem::query()->whereIn('lab_test_id', $tests->pluck('id'))
                ->whereNotIn('status', [LabItemStatus::Approved->value, LabItemStatus::Cancelled->value])
                ->whereHas('order', fn ($q) => $q->where('encounter_id', $encounter->id))->pluck('test_name');
            if ($pending->isNotEmpty()) {
                throw ValidationException::withMessages(['test_ids' => 'Already ordered for this visit: '.$pending->unique()->implode(', ').'.']);
            }
            $order = LabOrder::create([
                'branch_id' => $encounter->branch_id,
                'encounter_id' => $encounter->id,
                'patient_id' => $encounter->patient_id,
                'consultation_id' => $consultation->id,
                'ordered_by' => $doctor->id,
                'priority' => $data['priority'],
                'clinical_note' => $data['clinical_note'] ?? null,
            ]);
            foreach ($tests as $test) {
                $order->items()->create([
                    'branch_id' => $order->branch_id,
                    'lab_test_id' => $test->id,
                    'test_code' => $test->code,
                    'test_name' => $test->name,
                    'specimen' => $test->specimen,
                    'status' => LabItemStatus::Ordered,
                ]);
            }
            audit('lab.order.created', $order, null, ['encounter_id' => $encounter->id, 'item_count' => $tests->count()]);

            return $order;
        }, 3);
    }

    public function cancel(User $actor, LabOrderItem $item, string $reason): void
    {
        Gate::forUser($actor)->authorize('lab.orders.cancel');
        abort_unless($actor->belongsToBranch((int) $item->branch_id), 404);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a cancellation reason.']);
        }
        DB::transaction(function () use ($actor, $item, $reason) {
            $locked = LabOrderItem::query()->lockForUpdate()->findOrFail($item->id);
            if ($locked->status !== LabItemStatus::Ordered) {
                throw ValidationException::withMessages(['status' => 'Only an ordered item can be cancelled.']);
            }
            $locked->update([
                'status' => LabItemStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
            ]);
            audit('lab.item.cancelled', $locked, $reason);
        }, 3);
    }
}
