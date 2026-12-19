<?php

namespace App\Models;

use App\Enums\AdmissionStatus;
use App\Models\Concerns\BelongsToBranch;
use Carbon\CarbonImmutable;
use Database\Factories\AdmissionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One stay of a patient in the hospital, from admission to discharge.
 * `active_patient_id` equals `patient_id` while admitted and is NULL after
 * discharge; it is UNIQUE, so a patient can never have two open admissions.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $patient_id
 * @property int|null $attending_doctor_id
 * @property AdmissionStatus $status
 * @property int|null $active_patient_id
 * @property string $reason
 * @property CarbonImmutable $admitted_at
 * @property int $admitted_by
 * @property CarbonImmutable|null $discharged_at
 * @property int|null $discharged_by
 * @property string|null $discharge_note
 */
class Admission extends Model
{
    /** @use HasFactory<AdmissionFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id', 'patient_id', 'attending_doctor_id', 'status', 'active_patient_id', 'reason',
        'admitted_at', 'admitted_by', 'discharged_at', 'discharged_by', 'discharge_note',
    ];

    protected function casts(): array
    {
        return [
            'status' => AdmissionStatus::class,
            'admitted_at' => 'immutable_datetime',
            'discharged_at' => 'immutable_datetime',
        ];
    }

    public function isAdmitted(): bool
    {
        return $this->status === AdmissionStatus::Admitted;
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<User, $this> */
    public function attendingDoctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attending_doctor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function admittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admitted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function dischargedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discharged_by');
    }

    /** The bed the patient lies in now (none after discharge). @return HasOne<Bed, $this> */
    public function currentBed(): HasOne
    {
        return $this->hasOne(Bed::class, 'occupied_by_admission_id');
    }

    /** @return HasMany<AdmissionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(AdmissionEvent::class)->orderBy('occurred_at')->orderBy('id');
    }
}
