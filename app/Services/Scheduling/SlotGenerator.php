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

        $schedules = DoctorSchedule::query()
            ->where('doctor_id', $doctorId)
            ->where('is_active', true)
            ->where('weekday', $day->dayOfWeek)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->get()
            ->filter(fn (DoctorSchedule $s) => $this->coversDate($s, $day));

        if ($schedules->isEmpty()) {
            return collect();
        }

        $taken = Appointment::query()
            ->where('doctor_id', $doctorId)
            ->whereNotNull('slot_lock')
            ->where('slot_start', '>=', $day->utc())
            ->where('slot_start', '<', $day->addDay()->startOfDay()->utc())
            ->pluck('slot_start')
            ->mapWithKeys(fn ($start) => [CarbonImmutable::parse($start, 'UTC')->getTimestamp() => true]);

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
