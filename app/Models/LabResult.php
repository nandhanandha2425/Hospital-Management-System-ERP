<?php

namespace App\Models;

use App\Enums\LabFlag;
use App\Enums\LabResultStatus;
use App\Models\Concerns\BelongsToBranch;
use Database\Factories\LabResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One VERSION of a result. Never overwritten: a correction adds a new version and marks the old one superseded. */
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
            'returned_at' => 'immutable_datetime',
        ];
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
    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }
}
