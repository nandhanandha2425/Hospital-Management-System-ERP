<?php

namespace App\Models;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\VisitType;
use App\Models\Concerns\BelongsToBranch;
use Carbon\CarbonImmutable;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A booked OPD slot. `slot_lock` ("{doctor_id}|{slot_start}") is the portable
 * double-booking guard: the scheduling service sets it while the appointment is
 * active and NULLs it on cancel / no-show. `notes` is short and non-clinical and
 * uses the `encrypted` cast, so it is NOT searchable.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $doctor_id
 * @property CarbonImmutable $slot_start
 * @property CarbonImmutable $slot_end
 * @property VisitType $visit_type
 * @property AppointmentStatus $status
 * @property string|null $slot_lock
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property string|null $notes
 * @property int|null $created_by null when the patient booked online
 * @property AppointmentSource $source
 * @property int|null $patient_account_id the portal account that booked it
 */
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'patient_id',
        'doctor_id',
        'slot_start',
        'slot_end',
        'visit_type',
        'status',
        'slot_lock',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'notes',
        'created_by',
        'source',
        'patient_account_id',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['source' => 'staff'];

    protected function casts(): array
    {
        return [
            'slot_start' => 'immutable_datetime',
            'slot_end' => 'immutable_datetime',
            'visit_type' => VisitType::class,
            'status' => AppointmentStatus::class,
            'cancelled_at' => 'immutable_datetime',
            'notes' => 'encrypted',
            'source' => AppointmentSource::class,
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

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return BelongsTo<PatientAccount, $this> */
    public function patientAccount(): BelongsTo
    {
        return $this->belongsTo(PatientAccount::class);
    }

    /** True when the patient booked it through the patient portal. */
    public function bookedOnline(): bool
    {
        return $this->source === AppointmentSource::PatientPortal;
    }

    /** @return HasOne<Encounter, $this> */
    public function encounter(): HasOne
    {
        return $this->hasOne(Encounter::class);
    }
}
