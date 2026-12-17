<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Exceptions\ImmutableRecordException;
use Database\Factories\DispensingItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One batch-specific line of a dispensing, priced at the batch price at the time. */
class DispensingItem extends Model
{
    /** @use HasFactory<DispensingItemFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'dispensing_id',
        'prescription_item_id',
        'medicine_id',
        'medicine_batch_id',
        'quantity',
        'unit_price_paise',
        'line_total_paise',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw ImmutableRecordException::appendOnly('Dispensing item', 'update');
        });
        static::deleting(function () {
            throw ImmutableRecordException::appendOnly('Dispensing item', 'delete');
        });
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price_paise' => 'integer',
            'line_total_paise' => 'integer',
        ];
    }

    /** @return BelongsTo<Dispensing, $this> */
    public function dispensing(): BelongsTo
    {
        return $this->belongsTo(Dispensing::class);
    }

    /** @return BelongsTo<PrescriptionItem, $this> */
    public function prescriptionItem(): BelongsTo
    {
        return $this->belongsTo(PrescriptionItem::class, 'prescription_item_id');
    }

    /** @return BelongsTo<Medicine, $this> */
    public function medicine(): BelongsTo
    {
        return $this->belongsTo(Medicine::class);
    }

    /** @return BelongsTo<MedicineBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(MedicineBatch::class, 'medicine_batch_id');
    }
}
