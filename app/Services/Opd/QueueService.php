<?php

namespace App\Services\Opd;

use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Models\Encounter;
use App\Models\User;
use App\Services\Rbac\BranchScopeViolation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The OPD queue for one doctor and one hospital-local day.
 *
 * Order (see docs/opd-queue.md):
 *   1. in_consult before waiting;
 *   2. queue_priority, higher first (reception reorders / emergency bumps);
 *   3. the fairness key, earliest first:
 *        - walk-in: checked_in_at;
 *        - appointment, arrived no later than slot_start + grace: slot_start
 *          (an on-time appointment is not pushed back by walk-ins who arrived
 *          after its slot started);
 *        - appointment, arrived later than slot_start + grace: checked_in_at
 *          (a late patient queues by arrival, like a walk-in);
 *   4. token number (stable tie-break).
 *
 * Tokens are labels: the queue position is this order, not the token number.
 */
class QueueService
{
    public const MANAGE = 'queue.manage';

    public function __construct(
        private readonly TokenService $tokens,
        private readonly OpdClock $clock,
        private readonly EncounterStateMachine $machine,
    ) {}

    /**
     * Waiting and in-consult encounters of one doctor for a day, in queue order.
     *
     * @return Collection<int, Encounter>
     */
    public function forDoctor(User|int $doctor, CarbonInterface|string|null $date = null): Collection
    {
        $doctorId = $doctor instanceof User ? (int) $doctor->getKey() : $doctor;

        return $this->forDoctors([$doctorId], $date)->get($doctorId, new \Illuminate\Database\Eloquent\Collection);
    }

    /**
     * Queues of several doctors in one query, keyed by doctor id.
     *
     * @param  list<int>  $doctorIds
     * @return Collection<int, Collection<int, Encounter>>
     */
    public function forDoctors(array $doctorIds, CarbonInterface|string|null $date = null): Collection
    {
        if ($doctorIds === []) {
            return collect();
        }

        $rows = Encounter::query()
            ->with(['patient', 'appointment'])
            ->whereIn('doctor_id', $doctorIds)
            ->where('token_date', $this->clock->storedDate($this->clock->dateKey($date)))
            ->whereIn('status', [EncounterStatus::Waiting->value, EncounterStatus::InConsult->value])
            ->get();

        return $rows->groupBy('doctor_id')->map(fn (Collection $queue) => $this->sort($queue));
    }

    /**
     * @param  Collection<int, Encounter>  $encounters
     * @return Collection<int, Encounter>
     */
    public function sort(Collection $encounters): Collection
    {
        return $encounters->sort(fn (Encounter $a, Encounter $b) => $this->compare($a, $b))->values();
    }

    /** Negative when $a is served before $b. */
    public function compare(Encounter $a, Encounter $b): int
    {
        return [$this->statusRank($a), -$a->queue_priority, $this->fairnessKey($a)->getTimestamp(), $a->token_no]
            <=> [$this->statusRank($b), -$b->queue_priority, $this->fairnessKey($b)->getTimestamp(), $b->token_no];
    }

    /** The time a patient "joined" the queue for ordering purposes. */
    public function fairnessKey(Encounter $encounter): CarbonImmutable
    {
        $arrived = $encounter->checked_in_at;
        $slot = $encounter->source === EncounterSource::Appointment ? $encounter->appointment?->slot_start : null;

        if ($slot === null) {
            return $arrived;
        }

        return $arrived->lte($slot->addMinutes($this->clock->graceMinutes())) ? $slot : $arrived;
    }

    /**
     * Move a waiting patient: either to an explicit `$priority` (emergency
     * bump), or to a 1-based `$position` among the waiting patients. Needs
     * queue.manage and a reason; stores the reason and audits queue.reordered.
     */
    public function reorder(Encounter $encounter, string $reason, User $by, ?int $priority = null, ?int $position = null): Encounter
    {
        if (($priority === null) === ($position === null)) {
            throw new InvalidArgumentException('Give exactly one of priority or position.');
        }

        $reason = $this->requireReason($reason);
        $this->assertMayManage($by, $encounter);

        return DB::transaction(function () use ($encounter, $reason, $priority, $position) {
            $this->tokens->lockCounter((int) $encounter->doctor_id, $this->clock->dateKey($encounter->token_date->toDateString()), (int) $encounter->branch_id);

            $waiting = $this->forDoctor((int) $encounter->doctor_id, $encounter->token_date->toDateString())
                ->filter(fn (Encounter $e) => $e->status === EncounterStatus::Waiting)
                ->values();

            $target = $waiting->first(fn (Encounter $e) => $e->is($encounter)) ?? throw OpdActionRejected::notWaiting();
            $from = $waiting->search(fn (Encounter $e) => $e->is($target)) + 1;

            $adjusted = [];
            if ($priority !== null) {
                $target->queue_priority = $priority;
            } else {
                $adjusted = $this->placeAt($waiting, $target, $position);
            }

            $target->queue_reorder_reason = mb_substr($reason, 0, 255);
            $target->save();
            foreach ($adjusted as $other) {
                $other->save();
            }

            $to = $this->sort($waiting)->search(fn (Encounter $e) => $e->is($target)) + 1;

            audit('queue.reordered', $target, $reason, [
                'doctor_id' => (int) $target->doctor_id,
                'from_position' => $from,
                'to_position' => $to,
                'queue_priority' => $target->queue_priority,
                'adjusted_encounter_ids' => array_map(fn (Encounter $e) => (int) $e->getKey(), $adjusted),
            ]);

            return $target;
        });
    }

    /** One step earlier ('up') or later ('down') among waiting patients. */
    public function move(Encounter $encounter, string $direction, string $reason, User $by): Encounter
    {
        if (! in_array($direction, ['up', 'down'], true)) {
            throw new InvalidArgumentException('Direction must be up or down.');
        }

        $waiting = $this->forDoctor((int) $encounter->doctor_id, $encounter->token_date->toDateString())
            ->filter(fn (Encounter $e) => $e->status === EncounterStatus::Waiting)
            ->values();
        $index = $waiting->search(fn (Encounter $e) => $e->is($encounter));
        if ($index === false) {
            throw OpdActionRejected::notWaiting();
        }

        $position = $index + 1 + ($direction === 'up' ? -1 : 1);
        if ($position < 1 || $position > $waiting->count()) {
            throw OpdActionRejected::cannotMove($direction);
        }

        return $this->reorder($encounter, $reason, $by, position: $position);
    }

    /** Take a patient out of the queue (left, wrong doctor ...). Audited by the state machine. */
    public function cancel(Encounter $encounter, string $reason, User $by): Encounter
    {
        $reason = $this->requireReason($reason);
        $this->assertMayManage($by, $encounter);

        return $this->machine->cancel($encounter, $by, mb_substr($reason, 0, 255));
    }

    /**
     * Put $target at $position (1-based) and change as few priorities as
     * needed so the sort reproduces that order. Prefers changing only the
     * target; if its neighbours leave no room, raises the entries above it.
     *
     * @param  Collection<int, Encounter>  $waiting  current order
     * @return list<Encounter> other encounters whose priority changed
     */
    private function placeAt(Collection $waiting, Encounter $target, int $position): array
    {
        $order = $waiting->reject(fn (Encounter $e) => $e->is($target))->values()->all();
        $position = max(1, min($position, count($order) + 1));
        array_splice($order, $position - 1, 0, [$target]);

        $above = $order[$position - 2] ?? null;
        $below = $order[$position] ?? null;

        $candidates = array_values(array_unique(array_filter([
            $below?->queue_priority, $below ? $below->queue_priority + 1 : null,
            $above?->queue_priority, $above ? $above->queue_priority - 1 : null,
            $target->queue_priority,
        ], fn ($p) => $p !== null)));

        $original = $target->queue_priority;
        foreach ($candidates as $candidate) {
            $target->queue_priority = $candidate;
            if (($above === null || $this->compare($above, $target) < 0) && ($below === null || $this->compare($target, $below) < 0)) {
                return [];
            }
        }
        $target->queue_priority = $original;

        // No single value fits: walk up from the bottom raising whoever would sort too late.
        $changed = [];
        for ($i = count($order) - 2; $i >= 0; $i--) {
            if ($this->compare($order[$i], $order[$i + 1]) >= 0) {
                $order[$i]->queue_priority = $order[$i + 1]->queue_priority + 1;
                if (! $order[$i]->is($target)) {
                    $changed[$order[$i]->getKey()] = $order[$i];
                }
            }
        }

        return array_values($changed);
    }

    private function statusRank(Encounter $encounter): int
    {
        return $encounter->status === EncounterStatus::InConsult ? 0 : 1;
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw OpdActionRejected::reasonRequired();
        }

        return $reason;
    }

    private function assertMayManage(User $by, Encounter $encounter): void
    {
        if (! $by->hasPermission(self::MANAGE)) {
            throw new AuthorizationException('You may not manage the queue.');
        }
        if (! $by->belongsToBranch((int) $encounter->branch_id)) {
            throw new BranchScopeViolation('You cannot manage another branch\'s queue.');
        }
    }
}
