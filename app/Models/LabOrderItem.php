<?php

namespace App\Models;

use App\Enums\LabItemStatus;
use App\Models\Concerns\BelongsToBranch;
use Database\Factories\LabOrderItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One ordered test: carries the sample lifecycle. Test fields are snapshots. */
class LabOrderItem extends Model
{
    /** @use HasFactory<LabOrderItemFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'lab_order_id',
        'lab_test_id',
        'test_code',
        'test_name',
        'specimen',
        'status',
        'accession_no',
        'collected_at',
        'collected_by',
        'received_at',
        'received_by',
        'rejected_at',
        'rejected_by',
        'rejection_reason',
        'rejection_count',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'doctor_viewed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => LabItemStatus::class,
            'collected_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'doctor_viewed_at' => 'immutable_datetime',
            'rejection_count' => 'integer',
        ];
    }

    /** @return BelongsTo<LabOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(LabOrder::class, 'lab_order_id');
    }

    /** @return BelongsTo<LabTest, $this> */
    public function test(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'lab_test_id');
    }

    /** @return BelongsTo<User, $this> */
    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return BelongsTo<User, $this> */
    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /** @return HasMany<LabResult, $this> */
    public function results(): HasMany
    {
        return $this->hasMany(LabResult::class)->orderBy('version');
    }
}
