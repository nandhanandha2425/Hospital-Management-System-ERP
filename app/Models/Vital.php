<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Carbon\CarbonImmutable;
use Database\Factories\VitalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One set of vital signs for an encounter. A correction inserts a NEW row and
 * points the old row's `superseded_by_id` at it; the old row stays.
 * Decimal columns are cast to fixed-scale strings to avoid float drift.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $encounter_id
 * @property int $patient_id
 * @property int $recorded_by
 * @property CarbonImmutable $recorded_at
 * @property int|null $bp_systolic
 * @property int|null $bp_diastolic
 * @property int|null $pulse
 * @property string|null $temperature_c
 * @property string|null $weight_kg
 * @property string|null $height_cm
 * @property int|null $spo2
 * @property int|null $superseded_by_id
 */
class Vital extends Model
{
    /** @use HasFactory<VitalFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'encounter_id',
        'patient_id',
        'recorded_by',
        'recorded_at',
        'bp_systolic',
        'bp_diastolic',
        'pulse',
        'temperature_c',
        'weight_kg',
        'height_cm',
        'spo2',
        'superseded_by_id',
    ];

    protected function casts(): array
    {
        return [
            'recorded_at' => 'immutable_datetime',
            'bp_systolic' => 'integer',
            'bp_diastolic' => 'integer',
            'pulse' => 'integer',
            'temperature_c' => 'decimal:1',
            'weight_kg' => 'decimal:2',
            'height_cm' => 'decimal:1',
            'spo2' => 'integer',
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

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** The newer row that replaced this one (null while this row is current). @return BelongsTo<Vital, $this> */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    /** The older row this correction replaced. @return HasOne<Vital, $this> */
    public function supersedes(): HasOne
    {
        return $this->hasOne(self::class, 'superseded_by_id');
    }
}
