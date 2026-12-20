<?php

namespace App\Services\Scheduling;

use App\Models\Appointment;
use App\Models\DoctorSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Turns a doctor's weekly templates (`doctor_schedules`) into the slots of one
 * calendar day in the HOSPITAL timezone (config hms.hospital_timezone).
 *
 * - Schedule `start_time`/`end_time` are hospital wall-clock times; slots are
 *   returned as UTC instants (that is what is stored).
 * - A slot must fit completely inside the window.
 * - A slot is `taken` when an appointment with a non-NULL `slot_lock` starts
 *   there, `past` when it starts at or before now, otherwise `free`.
 * - Overbooking does not exist: one appointment per doctor per slot.
 */
class SlotGenerator
{
    public static function timezone(): string
    {
        return (string) config('hms.hospital_timezone', 'Asia/Kolkata');
    }

    /** A calendar day (Y-m-d, or any instant) as midnight in the hospital timezone. */
    public static function localDay(CarbonInterface|string $date): CarbonImmutable
    {
        $tz = self::timezone();

        return $date instanceof CarbonInterface
            ? CarbonImmutable::instance($date)->setTimezone($tz)->startOfDay()
            : CarbonImmutable::createFromFormat('!Y-m-d', $date, $tz);
    }

    /**
     * @return Collection<int, Slot> ordered by start
     */
    public function forDoctorOnDate(int $doctorId, CarbonInterface|string $date, ?int $branchId = null, ?CarbonInterface $now = null): Collection
    {
        $day = self::localDay($date);
        $now = CarbonImmutable::instance($now ?? now())->utc();

        $schedules = $this->schedules($doctorId, $branchId, $day->dayOfWeek)
            ->filter(fn (DoctorSchedule $s) => $this->coversDate($s, $day));

        if ($schedules->isEmpty()) {
            return collect();
        }

        return $this->build($day, $schedules, $this->taken($doctorId, $day, $day->addDay()->startOfDay()), $now);
    }

    /**
     * Free slots per local day for the next `$days` days (today first), with the
     * same rules as forDoctorOnDate. Days the doctor does not work are left out.
     *
     * @return array<string, array{free: int, first: Slot|null}> keyed by local Y-m-d
     */
    public function availability(int $doctorId, int $branchId, int $days, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $from = self::localDay($now);
        $until = $from->addDays(max(1, $days));

        $all = $this->schedules($doctorId, $branchId);
        if ($all->isEmpty()) {
            return [];
        }

        $taken = $this->taken($doctorId, $from, $until);
        $result = [];
        for ($day = $from; $day < $until; $day = $day->addDay()->startOfDay()) {
            $schedules = $all->filter(fn (DoctorSchedule $s) => (int) $s->weekday === $day->dayOfWeek && $this->coversDate($s, $day));
            if ($schedules->isEmpty()) {
                continue;
            }

            $free = $this->build($day, $schedules, $taken, $now)->filter(fn (Slot $slot) => $slot->status === Slot::FREE);
            $result[$day->format('Y-m-d')] = ['free' => $free->count(), 'first' => $free->first()];
        }

        return $result;
    }

    /** The earliest free slot in the next `$days` days, or null. */
    public function firstFree(int $doctorId, int $branchId, int $days, ?CarbonInterface $now = null): ?Slot
    {
        foreach ($this->availability($doctorId, $branchId, $days, $now) as $day) {
            if ($day['first'] !== null) {
                return $day['first'];
            }
        }

        return null;
    }

    /**
     * Active weekly templates. With a branch, read across the branch scope (the
     * caller names a branch it has verified, as staff screens and the patient
     * portal both do); without one, through the signed-in user's branches.
     *
     * @return Collection<int, DoctorSchedule>
     */
    private function schedules(int $doctorId, ?int $branchId, ?int $weekday = null): Collection
    {
        $query = $branchId !== null
            ? DoctorSchedule::acrossBranches()->where('branch_id', $branchId)
            : DoctorSchedule::query();

        return $query
            ->where('doctor_id', $doctorId)
            ->where('is_active', true)
            ->when($weekday !== null, fn ($q) => $q->where('weekday', $weekday))
            ->get();
    }

    /**
     * Start instants (UTC timestamps) the doctor is already booked for. Read in
     * every branch: `slot_lock` is unique per doctor, wherever the booking was made.
     *
     * @return Collection<int, bool>
     */
    private function taken(int $doctorId, CarbonImmutable $fromLocalDay, CarbonImmutable $untilLocalDay): Collection
    {
        return Appointment::acrossBranches()
            ->where('doctor_id', $doctorId)
            ->whereNotNull('slot_lock')
            ->where('slot_start', '>=', $fromLocalDay->utc())
            ->where('slot_start', '<', $untilLocalDay->utc())
            ->pluck('slot_start')
            ->mapWithKeys(fn ($start) => [CarbonImmutable::parse($start, 'UTC')->getTimestamp() => true]);
    }

    /**
     * @param  Collection<int, DoctorSchedule>  $schedules  templates that apply on `$day`
     * @param  Collection<int, bool>  $taken
     * @return Collection<int, Slot> ordered by start
     */
    private function build(CarbonImmutable $day, Collection $schedules, Collection $taken, CarbonImmutable $now): Collection
    {
        $slots = [];
        foreach ($schedules as $schedule) {
            $step = max(1, (int) $schedule->slot_minutes);
            $to = $this->at($day, $schedule->end_time);

            for ($start = $this->at($day, $schedule->start_time); $start->addMinutes($step) <= $to; $start = $start->addMinutes($step)) {
                $startUtc = $start->utc();
                $ts = $startUtc->getTimestamp();

                $slots[$ts] ??= new Slot(
                    $startUtc,
                    $startUtc->addMinutes($step),
                    isset($taken[$ts]) ? Slot::TAKEN : ($startUtc <= $now ? Slot::PAST : Slot::FREE),
                    $schedule->id,
                );
            }
        }

        ksort($slots);

        return collect(array_values($slots));
    }

    /** The slot starting exactly at `$start`, if the doctor works then. */
    public function find(int $doctorId, CarbonInterface $start, ?int $branchId = null, ?CarbonInterface $now = null): ?Slot
    {
        $startUtc = CarbonImmutable::instance($start)->utc();

        return $this->forDoctorOnDate($doctorId, $startUtc->setTimezone(self::timezone()), $branchId, $now)
            ->first(fn (Slot $slot) => $slot->start->equalTo($startUtc));
    }

    private function coversDate(DoctorSchedule $schedule, CarbonImmutable $day): bool
    {
        $date = $day->format('Y-m-d');

        return ($schedule->valid_from === null || $schedule->valid_from->format('Y-m-d') <= $date)
            && ($schedule->valid_to === null || $schedule->valid_to->format('Y-m-d') >= $date);
    }

    private function at(CarbonImmutable $day, string $time): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $day->setTime($h, $m, 0);
    }
}
