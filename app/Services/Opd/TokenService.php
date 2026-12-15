<?php

namespace App\Services\Opd;

use App\Models\Branch;
use App\Models\Encounter;
use App\Models\TokenCounter;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Per-doctor, per-day queue tokens (1, 2, 3 ... shown as T-01, T-02 ...).
 *
 * - One `token_counters` row per (doctor_id, token_date). The date is the
 *   hospital-local day, so numbering restarts every day with a new row.
 * - The row is created on first use (INSERT IGNORE, portable to MySQL,
 *   MariaDB and SQLite) and then locked with SELECT ... FOR UPDATE, so
 *   concurrent check-ins for the same doctor queue up behind each other.
 * - The next number is max(last_no, highest token already issued) + 1, so a
 *   number is never handed out twice even if the counter row were reset.
 * - UNIQUE (doctor_id, token_date, token_no) on `encounters` is the backstop.
 *
 * Call it inside the transaction that inserts the encounter: the lock is held
 * until that transaction commits, and a rollback also rolls back the counter
 * (no gap, and nobody ever held the rolled-back number).
 */
class TokenService
{
    public function __construct(private readonly OpdClock $clock) {}

    public function next(User|int $doctor, CarbonInterface|string $date, Branch|int $branch): int
    {
        $doctorId = $doctor instanceof User ? (int) $doctor->getKey() : $doctor;
        $branchId = $branch instanceof Branch ? (int) $branch->getKey() : $branch;
        $day = $this->clock->dateKey($date);

        return DB::transaction(function () use ($doctorId, $branchId, $day): int {
            $counter = $this->lockCounter($doctorId, $day, $branchId);

            $highestIssued = (int) Encounter::acrossBranches()
                ->where('doctor_id', $doctorId)
                ->where('token_date', $this->clock->storedDate($day))
                ->max('token_no');

            $next = max($counter->last_no, $highestIssued) + 1;
            $counter->last_no = $next;
            $counter->save();

            return $next;
        });
    }

    /**
     * Lock (creating if needed) the counter row for this doctor and day. Every
     * write to one doctor's queue for the day takes this lock first, which
     * serialises check-ins, walk-in duplicate checks and reorders.
     */
    public function lockCounter(int $doctorId, string $day, int $branchId): TokenCounter
    {
        $stored = $this->clock->storedDate($day);
        $find = fn (): ?TokenCounter => TokenCounter::query()
            ->where('doctor_id', $doctorId)
            ->where('token_date', $stored)
            ->lockForUpdate()
            ->first();

        $counter = $find();

        if ($counter === null) {
            $now = now();
            // A concurrent creator wins the UNIQUE (doctor_id, token_date) race; we then lock its row.
            TokenCounter::query()->insertOrIgnore([
                'branch_id' => $branchId,
                'doctor_id' => $doctorId,
                'token_date' => $stored,
                'last_no' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $counter = $find() ?? throw new RuntimeException('Token counter row could not be created.');
        }

        return $counter;
    }

    public static function label(int $tokenNo): string
    {
        return sprintf('T-%02d', $tokenNo);
    }
}
