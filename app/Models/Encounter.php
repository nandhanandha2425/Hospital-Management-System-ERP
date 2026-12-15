<?php

namespace App\Models;

use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Enums\EncounterType;
use App\Enums\FeeStatus;
use App\Models\Concerns\BelongsToBranch;
use Carbon\CarbonImmutable;
use Database\Factories\EncounterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A visit created at check-in. Holds the queue token, queue state and the
 * consultation fee status. Owned by the check-in service.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $doctor_id
 * @property int|null $appointment_id
 * @property EncounterType $type
 * @property EncounterSource $source
 * @property EncounterStatus $status
 * @property CarbonImmutable $token_date
 * @property int $token_no
 * @property int $queue_priority
 * @property string|null $queue_reorder_reason
 * @property CarbonImmutable $checked_in_at
 * @property CarbonImmutable|null $called_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property FeeStatus $fee_status
 * @property int $checked_in_by
 */
class Encounter extends Model
{
    /** @use HasFactory<EncounterFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'patient_id',
        'doctor_id',
        'appointment_id',
        'type',
        'source',
        'status',
        'token_date',
        'token_no',
        'queue_priority',
        'queue_reorder_reason',
        'checked_in_at',
        'called_at',
        'started_at',
        'completed_at',
        'cancelled_at',
        'cancel_reason',
        'fee_status',
        'checked_in_by',
    ];

    protected function casts(): array
    {
        return [
            'type' => EncounterType::class,
            'source' => EncounterSource::class,
            'status' => EncounterStatus::class,
            'fee_status' => FeeStatus::class,
            'token_date' => 'immutable_date',
            'token_no' => 'integer',
            'queue_priority' => 'integer',
            'checked_in_at' => 'immutable_datetime',
            'called_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<User, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    /** @return HasOne<Consultation, $this> */
    public function consultation(): HasOne
    {
        return $this->hasOne(Consultation::class);
    }

    /** @return HasMany<Vital, $this> */
    public function vitals(): HasMany
    {
        return $this->hasMany(Vital::class);
    }
}
