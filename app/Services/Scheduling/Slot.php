<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;

/** One bookable window of a doctor's day. `start`/`end` are UTC instants. */
final readonly class Slot
{
    public const FREE = 'free';

    public const TAKEN = 'taken';

    public const PAST = 'past';

    public function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public string $status,
        public int $scheduleId,
    ) {}

    public function isFree(): bool
    {
        return $this->status === self::FREE;
    }
}
