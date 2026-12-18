<?php

namespace App\Models;

use App\Enums\StockMovementType;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Exceptions\ImmutableRecordException;
use Database\Factories\StockMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only stock ledger row. Never updated or deleted. */
class StockMovement extends Model
{
    /** @use HasFactory<StockMovementFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'medicine_batch_id',
        'type',
        'quantity',
        'balance_after',
        'reason',
        'reference_type',
        'reference_id',
        'user_id',
        'occurred_at',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw ImmutableRecordException::appendOnly('Stock movement', 'update');
        });
        static::deleting(function () {
            throw ImmutableRecordException::appendOnly('Stock movement', 'delete');
        });
    }

    protected function casts(): array
    {
        return [
            'type' => StockMovementType::class,
            'quantity' => 'integer',
            'balance_after' => 'integer',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MedicineBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(MedicineBatch::class, 'medicine_batch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
