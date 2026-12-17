<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Database\Factories\MedicineBatchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A received lot of one medicine. `quantity_on_hand` is changed only by StockService (row lock + ledger row). */
class MedicineBatch extends Model
{
    /** @use HasFactory<MedicineBatchFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'medicine_id',
        'batch_no',
        'expiry_date',
        'unit_price_paise',
        'received_quantity',
        'quantity_on_hand',
        'supplier_name',
        'received_at',
        'received_by',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'unit_price_paise' => 'integer',
            'received_quantity' => 'integer',
            'quantity_on_hand' => 'integer',
            'received_at' => 'immutable_datetime',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Medicine, $this> */
    public function medicine(): BelongsTo
    {
        return $this->belongsTo(Medicine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class)->orderBy('id');
    }
}
