<?php

namespace App\Services\Opd;

use App\Models\Encounter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Hospital-local time and the OPD tunables.
 *
 * The database stores UTC (config app.timezone). The OPD "day" (token resets,
 * "today's" appointments, check-in windows) is the hospital's local day:
 * config `hms.timezone` when set, otherwise config `app.timezone`.
 *
 * Tunables (all optional; defaults shown) live under `config('hms.*')`:
 *   hms.timezone                  null (falls back to app.timezone)
 *   hms.checkin_early_minutes     60   check-in allowed this long before slot start
 *   hms.queue_grace_minutes       15   late arrivals beyond this are ordered by arrival time
 *   hms.queue_poll_seconds        15   default polling interval for queue screens (0 disables)
 */
final class OpdClock
{
    public function timezone(): string
    {
        $tz = config('hms.timezone') ?: config('app.timezone');

        return is_string($tz) && $tz !== '' ? $tz : 'UTC';
    }

    /** Current instant in the hospital timezone. */
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone());
    }

    /** Today's hospital-local date as Y-m-d. */
    public function today(): string
    {
        return $this->now()->toDateString();
    }

    /**
     * Normalise to a hospital-local Y-m-d. A string is taken as an already-local
     * date; a Carbon instance is converted to the hospital timezone first.
     */
    public function dateKey(CarbonInterface|string|null $date = null): string
    {
        if ($date === null) {
            return $this->today();
        }

        if (is_string($date)) {
            return CarbonImmutable::parse($date, $this->timezone())->toDateString();
        }

        return CarbonImmutable::instance($date)->setTimezone($this->timezone())->toDateString();
    }

    /**
     * The value Eloquent writes for a `date` cast on this connection, so raw
     * comparisons against `token_date` match rows written through models.
     */
    public function storedDate(string $day): string
    {
        return (string) (new Encounter)->fromDateTime(CarbonImmutable::parse($day, 'UTC')->startOfDay());
    }

    /**
     * UTC bounds [start, end) of a hospital-local day, for querying UTC datetimes.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function dayBoundsUtc(string $day): array
    {
        $start = CarbonImmutable::parse($day, $this->timezone())->startOfDay();

        return [$start->utc(), $start->addDay()->utc()];
    }

    public function checkinEarlyMinutes(): int
    {
        return max(0, (int) config('hms.checkin_early_minutes', 60));
    }

    public function graceMinutes(): int
    {
        return max(0, (int) config('hms.queue_grace_minutes', 15));
    }

    public function pollSeconds(): int
    {
        return max(0, (int) config('hms.queue_poll_seconds', 15));
    }
}
