<?php

namespace App\Services\Lab;

use App\Enums\LabItemStatus;
use App\Enums\LabResultStatus;
use App\Models\Encounter;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\LabTest;
use App\Models\User;
use App\Services\Rbac\Approvals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lab results: entry, two-person approval, return, amendment, and the
 * clinician/technician read side (docs/lab-results.md, docs/phase2-contract.md).
 *
 * Safety rules enforced HERE (controllers and policies only pre-check):
 * - Every write locks the item row first, then the result row, inside one
 *   transaction, and re-checks state on the locked rows.
 * - Approve/return re-read `entered_by` from the locked row and call
 *   Approvals::canApproveLabResult(): the entrant can never approve or return
 *   their own entry, whatever their permissions or the request says.
 * - The flag, unit and reference range come from the test catalogue, never
 *   from the request.
 * - Audit metadata holds ids, versions and user ids only. Result values and
 *   patient details are never logged or audited.
 */
class ResultService
{
    public const MIN_REASON = 5;

    public function __construct(
        private readonly ResultFlagger $flagger,
        private readonly ResultPresenter $presenter,
    ) {}

    /** Enter version N+1 for an item whose sample has been received. */
    public function enter(LabOrderItem $item, User $by, string $value, ?string $comment = null): LabResult
    {
        $this->assertHolds($by, 'lab.results.enter', (int) $item->branch_id);

        return DB::transaction(function () use ($item, $by, $value, $comment) {
            $locked = $this->lockItem((int) $item->getKey(), $by);

            if ($locked->status !== LabItemStatus::Received) {
                throw LabResultConflict::notAwaitingEntry();
            }

            $result = $this->insertVersion($locked, $by, $value, $comment, null);
            $locked->forceFill(['status' => LabItemStatus::Entered])->save();

            audit('lab.result.entered', $result, null, [
                'lab_order_item_id' => $locked->id,
                'lab_order_id' => $locked->lab_order_id,
                'version' => $result->version,
                'entered_by' => $result->entered_by,
            ]);

            return $result;
        });
    }

    /**
     * Second-person approval. Supersedes the previously approved version when
     * this is a correction, and resets the doctor's "viewed" mark so the
     * corrected result shows up as new.
     */
    public function approve(LabResult $result, User $by): LabResult
    {
        $this->assertHolds($by, 'lab.results.approve', (int) $result->branch_id);

        return DB::transaction(function () use ($result, $by) {
            $item = $this->lockItem((int) $result->lab_order_item_id, $by);
            $locked = $this->lockResult($result, $by);

            // Segregation of duties against the STORED entrant (never request input).
            if (! Approvals::canApproveLabResult($by, (int) $locked->entered_by)) {
                throw new AuthorizationException('You cannot approve a result you entered.');
            }

            if ($locked->status !== LabResultStatus::Entered || $item->status !== LabItemStatus::Entered) {
                throw LabResultConflict::notAwaitingApproval();
            }

            $locked->forceFill([
                'status' => LabResultStatus::Approved,
                'approved_by' => $by->id,
                'approved_at' => now(),
            ])->save();

            $superseded = LabResult::query()
                ->where('lab_order_item_id', $item->id)
                ->where('status', LabResultStatus::Approved->value)
                ->where('version', '<', $locked->version)
                ->lockForUpdate()
                ->get();

            foreach ($superseded as $previous) {
                $previous->status = LabResultStatus::Superseded;
                $previous->save();
            }

            $item->forceFill(['status' => LabItemStatus::Approved, 'doctor_viewed_at' => null])->save();

            audit('lab.result.approved', $locked, null, [
                'lab_order_item_id' => $item->id,
                'version' => $locked->version,
                'entered_by' => $locked->entered_by,
                'approved_by' => $by->id,
                'superseded_result_ids' => $superseded->pluck('id')->all(),
            ]);

            return $locked;
        });
    }

    /**
     * Send an entry back for correction. A first entry returns the item to
     * `received` (re-entry inserts the next version). A returned CORRECTION
     * leaves the item `approved`, because the earlier approved version is
     * still the valid result.
     */
    public function return(LabResult $result, User $by, string $reason): LabResult
    {
        $this->assertHolds($by, 'lab.results.approve', (int) $result->branch_id);
        $reason = $this->reason($reason, 'reason');

        return DB::transaction(function () use ($result, $by, $reason) {
            $item = $this->lockItem((int) $result->lab_order_item_id, $by);
            $locked = $this->lockResult($result, $by);

            if (! Approvals::canApproveLabResult($by, (int) $locked->entered_by)) {
                throw new AuthorizationException('You cannot return a result you entered.');
            }

            if ($locked->status !== LabResultStatus::Entered || $item->status !== LabItemStatus::Entered) {
                throw LabResultConflict::notAwaitingApproval();
            }

            $locked->forceFill([
                'status' => LabResultStatus::Returned,
                'returned_by' => $by->id,
                'returned_at' => now(),
                'return_reason' => $reason,
            ])->save();

            $stillApproved = LabResult::query()
                ->where('lab_order_item_id', $item->id)
                ->where('status', LabResultStatus::Approved->value)
                ->exists();

            $item->forceFill(['status' => $stillApproved ? LabItemStatus::Approved : LabItemStatus::Received])->save();

            audit('lab.result.returned', $locked, $reason, [
                'lab_order_item_id' => $item->id,
                'version' => $locked->version,
                'entered_by' => $locked->entered_by,
                'returned_by' => $by->id,
                'item_status' => $item->status->value,
            ]);

            return $locked;
        });
    }

    /**
     * Correct an approved result: insert version N+1 (status `entered`,
     * `amend_reason` required). Clinicians keep seeing the approved version
     * until a second person approves the correction.
     */
    public function amend(LabOrderItem $item, User $by, string $value, ?string $comment, string $reason): LabResult
    {
        $this->assertHolds($by, 'lab.results.enter', (int) $item->branch_id);
        $reason = $this->reason($reason, 'amend_reason');

        return DB::transaction(function () use ($item, $by, $value, $comment, $reason) {
            $locked = $this->lockItem((int) $item->getKey(), $by);

            $current = LabResult::query()
                ->where('lab_order_item_id', $locked->id)
                ->where('status', LabResultStatus::Approved->value)
                ->first();

            if ($locked->status !== LabItemStatus::Approved || $current === null) {
                throw LabResultConflict::notApproved();
            }

            $result = $this->insertVersion($locked, $by, $value, $comment, $reason);
            $locked->forceFill(['status' => LabItemStatus::Entered])->save();

            audit('lab.result.amended', $result, $reason, [
                'lab_order_item_id' => $locked->id,
                'version' => $result->version,
                'previous_result_id' => $current->id,
                'entered_by' => $result->entered_by,
            ]);

            return $result;
        });
    }

    /**
     * Results for an encounter's lab items. Clinicians get ONLY the current
     * approved version of each item; lab staff get every version with names.
     *
     * @return array<string, mixed>
     */
    public function forEncounter(Encounter $encounter, User $viewer): array
    {
        $this->assertHolds($viewer, 'lab.results.view', (int) $encounter->branch_id);

        $items = LabOrderItem::query()
            ->where('branch_id', $encounter->branch_id)
            ->whereHas('order', fn ($q) => $q->where('encounter_id', $encounter->id))
            ->with(['order.orderer', 'results.enterer', 'results.approver', 'results.returner'])
            ->orderBy('id')
            ->get();

        if (! self::seesAllVersions($viewer)) {
            $visible = $items->filter(fn (LabOrderItem $i) => $this->currentApproved($i) !== null);

            return [
                'view' => 'clinician',
                'results' => $visible->map(fn (LabOrderItem $i) => $this->presenter->clinicianItem($i, $this->currentApproved($i)))->values()->all(),
                'pending_count' => $items->filter(fn (LabOrderItem $i) => $i->status !== LabItemStatus::Cancelled && $this->currentApproved($i) === null)->count(),
            ];
        }

        return [
            'view' => 'laboratory',
            'results' => $items->filter(fn (LabOrderItem $i) => $i->results->isNotEmpty())
                ->map(fn (LabOrderItem $i) => $this->presenter->laboratoryItem($i))->values()->all(),
            'pending_count' => $items->filter(fn (LabOrderItem $i) => $i->results->isEmpty() && $i->status !== LabItemStatus::Cancelled)->count(),
        ];
    }

    /**
     * Record that a user opened an item's result page. Audited for everyone;
     * the ORDERING doctor's first view of the current approved version also
     * stamps `doctor_viewed_at` (clears "Results ready" on their dashboard).
     */
    public function recordView(LabOrderItem $item, LabResult $result, User $viewer): void
    {
        $ordering = ! self::seesAllVersions($viewer)
            && $result->isApproved()
            && (int) $item->order->ordered_by === (int) $viewer->id;

        if ($ordering && $item->doctor_viewed_at === null) {
            $item->forceFill(['doctor_viewed_at' => now()])->save();
        }

        audit('lab.result.viewed', $result, null, [
            'lab_order_item_id' => $item->id,
            'version' => $result->version,
            'ordering_doctor' => $ordering,
        ]);
    }

    /**
     * True for lab staff (enter/approve permission) who are not doctors. A
     * doctor always gets the clinician view, even holding extra roles.
     */
    public static function seesAllVersions(User $user): bool
    {
        return ! $user->hasRole('doctor')
            && ($user->hasPermission('lab.results.enter') || $user->hasPermission('lab.results.approve'));
    }

    /** The approved version clinicians may see (at most one per item at any time). */
    public function currentApproved(LabOrderItem $item): ?LabResult
    {
        return $item->results
            ->filter(fn (LabResult $r) => $r->status === LabResultStatus::Approved)
            ->sortByDesc('version')
            ->first();
    }

    private function insertVersion(LabOrderItem $item, User $by, string $value, ?string $comment, ?string $amendReason): LabResult
    {
        $test = LabTest::acrossBranches()
            ->whereKey($item->lab_test_id)
            ->where('branch_id', $item->branch_id)
            ->firstOrFail();

        $value = $this->flagger->normalise($test, $value);
        $comment = trim((string) $comment);

        $next = (int) LabResult::query()->where('lab_order_item_id', $item->id)->max('version') + 1;

        return LabResult::query()->create([
            'branch_id' => $item->branch_id,
            'lab_order_item_id' => $item->id,
            'version' => $next,
            'status' => LabResultStatus::Entered,
            'value' => $value,
            'unit' => $test->unit,
            'ref_range' => $this->flagger->refRange($test),
            'flag' => $this->flagger->flag($test, $value),
            'comment' => $comment === '' ? null : mb_substr($comment, 0, 500),
            'entered_by' => $by->id,
            'entered_at' => now(),
            'amend_reason' => $amendReason,
        ]);
    }

    /** Lock the item row and re-check its branch on the stored row (not the caller's model). */
    private function lockItem(int $itemId, User $by): LabOrderItem
    {
        $item = LabOrderItem::query()->whereKey($itemId)->lockForUpdate()->firstOrFail();

        if (! $by->belongsToBranch((int) $item->branch_id)) {
            throw new AuthorizationException;
        }

        return $item;
    }

    private function lockResult(LabResult $result, User $by): LabResult
    {
        $locked = LabResult::query()
            ->whereKey($result->getKey())
            ->where('lab_order_item_id', $result->lab_order_item_id)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $by->belongsToBranch((int) $locked->branch_id)) {
            throw new AuthorizationException;
        }

        return $locked;
    }

    private function assertHolds(User $user, string $permission, int $branchId): void
    {
        if (! $user->hasPermission($permission) || ! $user->belongsToBranch($branchId)) {
            throw new AuthorizationException;
        }
    }

    private function reason(string $reason, string $field): string
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < self::MIN_REASON) {
            throw ValidationException::withMessages([$field => 'Enter a reason of at least '.self::MIN_REASON.' characters.']);
        }

        return mb_substr($reason, 0, 255);
    }
}
