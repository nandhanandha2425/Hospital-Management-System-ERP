<?php

namespace App\Models;

use App\Enums\LabFlag;
use App\Enums\LabResultStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Exceptions\ImmutableLabResultException;
use Carbon\CarbonImmutable;
use Database\Factories\LabResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One VERSION of a result. Never overwritten: a correction adds a new version
 * and marks the old one superseded (docs/lab-results.md).
 *
 * Model-layer guard (same idea as Consultation):
 * - `entered` rows may only move to `approved` (approver stamped and NOT the
 *   entrant) or `returned` (returner and reason stamped). Value, unit, range,
 *   flag, entrant and version never change.
 * - `approved` rows are immutable except two controlled changes: the one-time
 *   release to the patient (`released_by` and `released_at` stamped together,
 *   never changed afterwards), and the flip to `superseded`, allowed only when
 *   a newer version of the same item is already approved. A row can carry a
 *   release only while approved; superseded rows keep it as history.
 * - `returned` and `superseded` rows are frozen.
 * - No row is ever deleted.
 *
 * Limits: the guard runs on model events, so raw query-builder writes
 * (`LabResult::query()->update()`, `DB::table()`) bypass it. Do not use them.
 * `value` is clinical data: keep it out of logs and audit metadata.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $lab_order_item_id
 * @property int $version
 * @property LabResultStatus $status
 * @property string $value
 * @property string|null $unit
 * @property string|null $ref_range
 * @property LabFlag $flag
 * @property string|null $comment
 * @property int $entered_by
 * @property CarbonImmutable $entered_at
 * @property int|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property int|null $released_by
 * @property CarbonImmutable|null $released_at
 * @property int|null $returned_by
 * @property CarbonImmutable|null $returned_at
 * @property string|null $return_reason
 * @property string|null $amend_reason
 */
class LabResult extends Model
{
    /** @use HasFactory<LabResultFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'lab_order_item_id',
        'version',
        'status',
        'value',
        'unit',
        'ref_range',
        'flag',
        'comment',
        'entered_by',
        'entered_at',
        'approved_by',
        'approved_at',
        'released_by',
        'released_at',
        'returned_by',
        'returned_at',
        'return_reason',
        'amend_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => LabResultStatus::class,
            'flag' => LabFlag::class,
            'version' => 'integer',
            'entered_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime',
        ];
    }

    /** Columns an `entered` row may change, and only while moving to approved/returned. */
    private const DECISION_COLUMNS = [
        'status', 'approved_by', 'approved_at', 'returned_by', 'returned_at', 'return_reason', 'updated_at',
    ];

    /** Columns the one-time release to the patient stamps on an approved row. */
    private const RELEASE_COLUMNS = ['released_by', 'released_at', 'updated_at'];

    protected static function booted(): void
    {
        static::creating(function (LabResult $result) {
            if ($result->status === LabResultStatus::Approved) {
                self::assertDistinctApprover($result);
            }

            if ($result->released_by !== null || $result->released_at !== null) {
                self::assertCompleteRelease($result);
            }
        });

        static::updating(function (LabResult $result) {
            $from = (string) $result->getRawOriginal('status');
            $to = $result->status instanceof LabResultStatus ? $result->status->value : (string) $result->status;

            match ($from) {
                LabResultStatus::Entered->value => self::guardDecision($result, $to),
                LabResultStatus::Approved->value => $to === LabResultStatus::Approved->value
                    ? self::guardRelease($result)
                    : self::guardSupersede($result, $to),
                default => throw ImmutableLabResultException::frozen($from),
            };
        });

        static::deleting(function () {
            throw ImmutableLabResultException::delete();
        });
    }

    private static function guardDecision(LabResult $result, string $to): void
    {
        foreach (array_keys($result->getDirty()) as $column) {
            if (! in_array($column, self::DECISION_COLUMNS, true)) {
                throw ImmutableLabResultException::field($column);
            }
        }

        if ($to === LabResultStatus::Approved->value) {
            self::assertDistinctApprover($result);

            return;
        }

        if ($to === LabResultStatus::Returned->value) {
            if ($result->returned_by === null || trim((string) $result->return_reason) === '') {
                throw ImmutableLabResultException::transition('entered', 'returned without a returner and reason');
            }

            return;
        }

        throw ImmutableLabResultException::transition(LabResultStatus::Entered->value, $to);
    }

    /** The only change to a row that stays approved: stamping the release, once. */
    private static function guardRelease(LabResult $result): void
    {
        $other = array_diff(array_keys($result->getDirty()), self::RELEASE_COLUMNS);
        $alreadyReleased = $result->getRawOriginal('released_by') !== null || $result->getRawOriginal('released_at') !== null;

        if ($other !== [] || $alreadyReleased) {
            throw ImmutableLabResultException::frozen(LabResultStatus::Approved->value);
        }

        self::assertCompleteRelease($result);
    }

    /** A release names who and when, and only an approved result can carry one. */
    private static function assertCompleteRelease(LabResult $result): void
    {
        if ($result->status !== LabResultStatus::Approved) {
            throw ImmutableLabResultException::releaseNotApproved();
        }

        if ($result->released_by === null || $result->released_at === null) {
            throw ImmutableLabResultException::incompleteRelease();
        }
    }

    private static function guardSupersede(LabResult $result, string $to): void
    {
        $dirty = array_diff(array_keys($result->getDirty()), ['status', 'updated_at']);

        if ($to !== LabResultStatus::Superseded->value || $dirty !== []) {
            throw ImmutableLabResultException::frozen(LabResultStatus::Approved->value);
        }

        $newerApproved = self::query()
            ->withoutGlobalScopes()
            ->where('lab_order_item_id', $result->getRawOriginal('lab_order_item_id'))
            ->where('version', '>', (int) $result->getRawOriginal('version'))
            ->where('status', LabResultStatus::Approved->value)
            ->exists();

        if (! $newerApproved) {
            throw ImmutableLabResultException::supersede();
        }
    }

    private static function assertDistinctApprover(LabResult $result): void
    {
        $approver = $result->approved_by;

        if ($approver === null || $result->approved_at === null || (int) $approver === (int) $result->entered_by) {
            throw ImmutableLabResultException::selfApproval();
        }
    }

    public function isApproved(): bool
    {
        return $this->status === LabResultStatus::Approved;
    }

    /** Released to the patient portal by the treating doctor (approved rows only). */
    public function isReleased(): bool
    {
        return $this->isApproved() && $this->released_at !== null;
    }

    /** @return BelongsTo<LabOrderItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(LabOrderItem::class, 'lab_order_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function enterer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    /** @return BelongsTo<User, $this> */
    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }
}
