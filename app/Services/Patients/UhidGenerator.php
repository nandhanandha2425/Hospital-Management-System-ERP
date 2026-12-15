<?php

namespace App\Services\Patients;

use App\Models\Branch;
use App\Models\Patient;
use App\Models\UhidCounter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Allocates the next UHID for a branch: `{branch.code}-{number:06d}`
 * (BR1-000231). Numbers are never reused.
 *
 * Portable locking: the counter row is advanced with a single atomic
 * `UPDATE ... SET last_number = last_number + 1` (which takes the row's
 * write lock on MySQL/MariaDB and the database write lock on SQLite) and
 * then re-read `FOR UPDATE` inside the same transaction. A missing counter
 * row is created on first use; a concurrent creator loses on the unique
 * `branch_id` index and simply retries the update.
 *
 * Call it inside the transaction that inserts the patient: if that
 * transaction rolls back, the number was never handed out and is not lost
 * to anyone else (the lock is held until commit). A number that is already
 * taken by an existing patient (imported or hand-made data) is skipped.
 */
class UhidGenerator
{
    public function next(Branch|int $branch): string
    {
        $branch = $branch instanceof Branch ? $branch : Branch::query()->findOrFail($branch);

        return DB::transaction(function () use ($branch): string {
            do {
                $uhid = sprintf('%s-%06d', strtoupper($branch->code), $this->advance($branch->id));
            } while (Patient::acrossBranches()->where('uhid', $uhid)->exists());

            return $uhid;
        });
    }

    private function advance(int $branchId): int
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $updated = UhidCounter::query()
                ->where('branch_id', $branchId)
                ->update(['last_number' => DB::raw('last_number + 1'), 'updated_at' => now()]);

            if ($updated === 0) {
                try {
                    UhidCounter::query()->create(['branch_id' => $branchId, 'last_number' => 1]);

                    return 1;
                } catch (UniqueConstraintViolationException) {
                    continue; // another request created it first: retry the update
                }
            }

            return (int) UhidCounter::query()
                ->where('branch_id', $branchId)
                ->lockForUpdate()
                ->value('last_number');
        }

        throw new \RuntimeException('Could not allocate a UHID for branch '.$branchId.'.');
    }
}
