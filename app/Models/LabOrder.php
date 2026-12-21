<?php

namespace App\Models;

use App\Enums\LabPriority;
use App\Models\Concerns\BelongsToBranch;
use Database\Factories\LabOrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A doctor's lab order for an encounter. Its status is derived from its items. */
class LabOrder extends Model
{
    /** @use HasFactory<LabOrderFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'encounter_id',
        'patient_id',
        'consultation_id',
        'ordered_by',
        'priority',
        'clinical_note',
    ];

    protected function casts(): array
    {
        return [
            'priority' => LabPriority::class,
            'release_covering_doctor_id' => 'integer',
            'release_coverage_until' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Encounter, $this> */
    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Consultation, $this> */
    public function consultation(): BelongsTo
    {
        return $this->belongsTo(Consultation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function orderer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    /** @return BelongsTo<User, $this> */
    public function releaseCoveringDoctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'release_covering_doctor_id');
    }

    /** @return HasMany<LabOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(LabOrderItem::class)->orderBy('id');
    }
}
