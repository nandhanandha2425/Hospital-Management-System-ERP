<?php

namespace App\Services\Opd;

use App\Enums\AppointmentStatus;
use App\Enums\EncounterStatus;
use App\Models\Appointment;
use App\Models\Encounter;
use Carbon\CarbonImmutable;

/**
 * A cheap version string for "has anything on these queues changed?".
 *
 * One aggregate query over the (doctor_id, token_date, status) index (plus
 * one over today's appointments for the desk). Any check-in, status change,
 * reorder or cancel changes count / MAX(id) / MAX(updated_at) / status sums /
 * SUM(queue_priority). The current minute is mixed in because the payload's
 * waiting_minutes ticks once a minute, so a 15 s poller gets at most ~1 full
 * response per minute when nothing else happens, and 304s otherwise.
 */
class QueueFingerprint
{
    public function __construct(private readonly OpdClock $clock) {}

    /** @param  list<int>  $doctorIds */
    public function version(array $doctorIds, string $day, CarbonImmutable $now, bool $withAppointments = false): string
    {
        $parts = [$day, $now->format('YmdHi'), implode(',', $doctorIds)];

        if ($doctorIds !== []) {
            $enc = Encounter::query()
                ->whereIn('doctor_id', $doctorIds)
                ->where('token_date', $this->clock->storedDate($day))
                ->selectRaw(
                    'COUNT(*) AS n, MAX(id) AS max_id, MAX(updated_at) AS touched, COALESCE(SUM(queue_priority), 0) AS prio,'
                    .' SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS waiting, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS consulting',
                    [EncounterStatus::Waiting->value, EncounterStatus::InConsult->value],
                )
                ->toBase()
                ->first();
            $parts[] = json_encode($enc);

            if ($withAppointments) {
                [$from, $to] = $this->clock->dayBoundsUtc($day);
                $appt = Appointment::query()
                    ->whereIn('doctor_id', $doctorIds)
                    ->where('slot_start', '>=', $from)
                    ->where('slot_start', '<', $to)
                    ->selectRaw(
                        'COUNT(*) AS n, MAX(id) AS max_id, MAX(updated_at) AS touched, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS booked',
                        [AppointmentStatus::Booked->value],
                    )
                    ->toBase()
                    ->first();
                $parts[] = json_encode($appt);
            }
        }

        return substr(hash('sha256', implode('|', $parts)), 0, 32);
    }
}
