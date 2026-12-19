<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Exceptions\ImmutableRecordException;
use Database\Factories\DispensingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One hand-over of medicines against a prescription (partial dispensing allowed; many per prescription). Immutable record. */
class Dispensing extends Model
{
    /** @use HasFactory<DispensingFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'prescription_id',
        'patient_id',
        'encounter_id',
        'dispensed_by',
        'dispensed_at',
        'note',
        'idempotency_key',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw ImmutableRecordException::appendOnly('Dispensing', 'update');
        });
        static::deleting(function () {
            throw ImmutableRecordException::appendOnly('Dispensing', 'delete');
        });
    }

    protected function casts(): array
    {
        return [
            'dispensed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Prescription, $this> */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Encounter, $this> */
    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    /** @return BelongsTo<User, $this> */
    public function dispenser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispensed_by');
    }

    /** @return HasMany<DispensingItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(DispensingItem::class)->orderBy('id');
    }
}
