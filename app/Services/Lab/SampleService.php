<?php

namespace App\Services\Lab;

use App\Enums\LabItemStatus;
use App\Models\LabOrderItem;
use App\Models\User;
use App\Services\Opd\OpdClock;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SampleService
{
    public function __construct(private readonly OpdClock $clock) {}

    public function collect(User $actor, LabOrderItem $item): void
    {
        Gate::forUser($actor)->authorize('lab.samples.collect');
        $this->transition($actor, $item, LabItemStatus::Ordered, function ($locked) use ($actor) {
            $day = $this->clock->now();
            $key = ['branch_id' => $locked->branch_id, 'counter_date' => $day->toDateString()];
            $counters = DB::table('lab_accession_counters');
            // Initialise or lock the existing sequence without resetting its last number.
            $counters->upsert([...$key, 'last_no' => 0, 'created_at' => now(), 'updated_at' => now()], array_keys($key), ['updated_at']);
            $sequence = $counters->where($key);
            $next = $sequence->lockForUpdate()->firstOrFail()->last_no + 1;
            if ($next > 9999) {
                throw ValidationException::withMessages(['accession_no' => 'The daily accession sequence is full for this branch.']);
            }
            $accession = sprintf('L%s-%s-%04d', $locked->branch->code, $day->format('ymd'), $next);
            $sequence->update(['last_no' => $next, 'updated_at' => now()]);
            $locked->update([
                'status' => LabItemStatus::Collected,
                'accession_no' => $accession,
                'collected_at' => $day->utc(),
                'collected_by' => $actor->id,
            ]);
            audit('lab.sample.collected', $locked, null, ['accession_no' => $accession]);
        });
    }

    public function receive(User $actor, LabOrderItem $item): void
    {
        Gate::forUser($actor)->authorize('lab.samples.receive');
        $this->transition($actor, $item, LabItemStatus::Collected, function ($locked) use ($actor) {
            $locked->update(['status' => LabItemStatus::Received, 'received_at' => now(), 'received_by' => $actor->id]);
            audit('lab.sample.received', $locked, null, ['accession_no' => $locked->accession_no]);
        });
    }

    public function reject(User $actor, LabOrderItem $item, string $reason): void
    {
        Gate::forUser($actor)->authorize('lab.samples.receive');
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a sample rejection reason.']);
        }
        $this->transition($actor, $item, LabItemStatus::Collected, function ($locked) use ($actor, $reason) {
            $accession = $locked->accession_no;
            $locked->update([
                'status' => LabItemStatus::Ordered,
                'accession_no' => null,
                'collected_at' => null,
                'collected_by' => null,
                'rejected_at' => now(),
                'rejected_by' => $actor->id,
                'rejection_reason' => $reason,
                'rejection_count' => $locked->rejection_count + 1,
            ]);
            audit('lab.sample.rejected', $locked, $reason, ['accession_no' => $accession]);
        });
    }

    private function transition(User $actor, LabOrderItem $item, LabItemStatus $expected, Closure $action): void
    {
        abort_unless($actor->belongsToBranch((int) $item->branch_id), 404);
        DB::transaction(function () use ($item, $expected, $action) {
            $locked = LabOrderItem::query()->lockForUpdate()->findOrFail($item->id);
            if ($locked->status !== $expected) {
                throw ValidationException::withMessages(['status' => "This action requires an item marked {$expected->value}."]);
            }
            $action($locked);
        }, 3);
    }
}
