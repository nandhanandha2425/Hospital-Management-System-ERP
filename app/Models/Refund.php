<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\RefundStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Exceptions\ImmutableRefundException;
use Carbon\CarbonImmutable;
use Database\Factories\RefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A refund request against one payment (docs/refunds.md). The approver must
 * differ from the requester (Approvals::canApproveRefund, checked by
 * RefundService on the locked row).
 *
 * Model-layer guard (same idea as Payment and LabResult):
 * - created as `requested` (positive amount, requester, time, no decision
 *   fields), or as a COMPLETE decision (fixtures/seeders): approved needs a
 *   decider who is not the requester, a time and a refund method; rejected
 *   needs a decider, a time and a note;
 * - a `requested` row may only move to `approved` or `rejected`, changing only
 *   the decision columns; amount, payment, invoice, requester, reason never change;
 * - `approved` and `rejected` rows are frozen;
 * - no row is ever deleted.
 *
 * Limits: the guard runs on model events, so raw query-builder writes
 * (`Refund::query()->update()`, `DB::table()`) bypass it. Do not use them.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $invoice_id
 * @property int $payment_id
 * @property int $amount_paise
 * @property string $reason
 * @property RefundStatus $status
 * @property int $requested_by
 * @property CarbonImmutable $requested_at
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property string|null $refund_method
 */
class Refund extends Model
{
    /** @use HasFactory<RefundFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'invoice_id',
        'payment_id',
        'amount_paise',
        'reason',
        'status',
        'requested_by',
        'requested_at',
        'decided_by',
        'decided_at',
        'decision_note',
        'refund_method',
        'idempotency_key',
    ];

    /** Columns a `requested` row may change, and only while moving to approved/rejected. */
    private const DECISION_COLUMNS = ['status', 'decided_by', 'decided_at', 'decision_note', 'refund_method', 'updated_at'];

    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
            'status' => RefundStatus::class,
            'requested_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Refund $refund) {
            if ((int) $refund->amount_paise <= 0 || $refund->requested_by === null || $refund->requested_at === null) {
                throw ImmutableRefundException::invalidCreate();
            }

            match (self::statusValue($refund->status)) {
                RefundStatus::Requested->value => self::assertUndecided($refund),
                RefundStatus::Approved->value => self::assertApproved($refund, (int) $refund->requested_by),
                RefundStatus::Rejected->value => self::assertRejected($refund),
                default => throw ImmutableRefundException::invalidCreate(),
            };
        });

        static::updating(function (Refund $refund) {
            $from = (string) $refund->getRawOriginal('status');

            if ($from !== RefundStatus::Requested->value) {
                throw ImmutableRefundException::frozen($from);
            }

            foreach (array_keys($refund->getDirty()) as $column) {
                if (! in_array($column, self::DECISION_COLUMNS, true)) {
                    throw ImmutableRefundException::field($column);
                }
            }

            $to = self::statusValue($refund->status);

            match ($to) {
                // Compare with the STORED requester, never the in-memory attribute.
                RefundStatus::Approved->value => self::assertApproved($refund, (int) $refund->getRawOriginal('requested_by')),
                RefundStatus::Rejected->value => self::assertRejected($refund),
                default => throw ImmutableRefundException::transition($from, $to),
            };
        });

        static::deleting(function () {
            throw ImmutableRefundException::delete();
        });
    }

    private static function statusValue(mixed $status): string
    {
        return $status instanceof RefundStatus ? $status->value : (string) $status;
    }

    private static function assertUndecided(Refund $refund): void
    {
        if ($refund->decided_by !== null || $refund->decided_at !== null || $refund->refund_method !== null || $refund->decision_note !== null) {
            throw ImmutableRefundException::invalidCreate();
        }
    }

    private static function assertApproved(Refund $refund, int $requestedBy): void
    {
        if ($refund->decided_by === null || $refund->decided_at === null || (int) $refund->decided_by === $requestedBy) {
            throw ImmutableRefundException::selfApproval();
        }

        if (PaymentMethod::tryFrom((string) $refund->refund_method) === null) {
            throw ImmutableRefundException::incompleteDecision(RefundStatus::Approved->value);
        }
    }

    private static function assertRejected(Refund $refund): void
    {
        if ($refund->decided_by === null || $refund->decided_at === null
            || trim((string) $refund->decision_note) === '' || $refund->refund_method !== null) {
            throw ImmutableRefundException::incompleteDecision(RefundStatus::Rejected->value);
        }
    }

    public function isRequested(): bool
    {
        return $this->status === RefundStatus::Requested;
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
