<?php

namespace App\Services\Opd;

use App\Enums\EncounterStatus;
use App\Models\Encounter;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only place that changes Encounter::status.
 *
 *   waiting -> in_consult   callIn()   (doctor opens / calls in the patient)
 *   in_consult -> waiting   release()  (doctor steps away; patient goes back to the queue)
 *   in_consult -> completed complete() (called when the consultation is signed)
 *   waiting|in_consult -> cancelled   cancel() (needs a reason)
 *
 * Completed and cancelled encounters are final. Every transition is audited
 * with IDs only (never patient data) and runs under a row lock so two
 * screens cannot move the same encounter at once.
 */
class EncounterStateMachine
{
    /** @var array<string, list<string>> */
    private const ALLOWED = [
        'waiting' => ['in_consult', 'cancelled'],
        'in_consult' => ['waiting', 'completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    public function callIn(Encounter $encounter, User $by): Encounter
    {
        return $this->move($encounter, EncounterStatus::InConsult, $by, 'queue.called_in');
    }

    public function release(Encounter $encounter, User $by): Encounter
    {
        return $this->move($encounter, EncounterStatus::Waiting, $by, 'queue.released');
    }

    public function complete(Encounter $encounter, User $by): Encounter
    {
        return $this->move($encounter, EncounterStatus::Completed, $by, 'encounter.completed');
    }

    public function cancel(Encounter $encounter, User $by, string $reason): Encounter
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('A reason is required to cancel an encounter.');
        }

        return $this->move($encounter, EncounterStatus::Cancelled, $by, 'encounter.cancelled', $reason);
    }

    public function canMove(EncounterStatus $from, EncounterStatus $to): bool
    {
        return in_array($to->value, self::ALLOWED[$from->value], true);
    }

    private function move(Encounter $encounter, EncounterStatus $to, User $by, string $auditAction, ?string $reason = null): Encounter
    {
        return DB::transaction(function () use ($encounter, $to, $by, $auditAction, $reason) {
            $locked = Encounter::query()->whereKey($encounter->getKey())->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (! $this->canMove($from, $to)) {
                throw InvalidEncounterTransition::between($from, $to);
            }

            $now = now();
            $locked->status = $to;
            match ($to) {
                EncounterStatus::InConsult => $locked->forceFill([
                    'called_at' => $locked->called_at ?? $now,
                    'started_at' => $locked->started_at ?? $now,
                ]),
                EncounterStatus::Waiting => $locked->forceFill(['called_at' => null]),
                EncounterStatus::Completed => $locked->forceFill(['completed_at' => $now]),
                EncounterStatus::Cancelled => $locked->forceFill(['cancelled_at' => $now, 'cancel_reason' => $reason]),
            };
            $locked->save();

            audit($auditAction, $locked, $reason, [
                'from' => $from->value,
                'to' => $to->value,
                'actor_id' => $by->getKey(),
            ]);

            return $locked;
        });
    }
}
