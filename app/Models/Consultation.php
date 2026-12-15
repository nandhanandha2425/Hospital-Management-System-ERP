<?php

namespace App\Models;

use App\Enums\ConsultationStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Exceptions\ImmutableRecordException;
use Carbon\CarbonImmutable;
use Database\Factories\ConsultationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The doctor's note for an encounter. Draft notes are editable. Once
 * `status` is `signed` the row is immutable: any Eloquent update or delete
 * throws ImmutableRecordException. Corrections go in `consultation_addenda`.
 *
 * Limits: the guard runs on model events, so raw query-builder writes
 * (`Consultation::query()->update()`, `DB::table()`) bypass it. Do not use them.
 *
 * `notes` uses the `encrypted` cast, so it is NOT searchable or indexable.
 * `chief_complaint` and `diagnosis` are stored in clear text (reporting needs
 * them), so keep them out of logs and audit metadata.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $encounter_id
 * @property int $doctor_id
 * @property string|null $chief_complaint
 * @property string|null $notes
 * @property string|null $diagnosis
 * @property ConsultationStatus $status
 * @property CarbonImmutable|null $signed_at
 * @property int|null $signed_by
 */
class Consultation extends Model
{
    /** @use HasFactory<ConsultationFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'encounter_id',
        'doctor_id',
        'chief_complaint',
        'notes',
        'diagnosis',
        'status',
        'signed_at',
        'signed_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => ConsultationStatus::class,
            'signed_at' => 'immutable_datetime',
            'notes' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Consultation $consultation) {
            if ($consultation->getRawOriginal('status') === ConsultationStatus::Signed->value) {
                throw ImmutableRecordException::signedConsultation();
            }

            // Signing a draft stamps the time if the caller did not.
            if ($consultation->status === ConsultationStatus::Signed && $consultation->signed_at === null) {
                $consultation->signed_at = now();
            }
        });

        static::deleting(function (Consultation $consultation) {
            if ($consultation->getRawOriginal('status') === ConsultationStatus::Signed->value) {
                throw ImmutableRecordException::signedConsultation();
            }
        });
    }

    public function isSigned(): bool
    {
        return $this->status === ConsultationStatus::Signed;
    }

    /** @return BelongsTo<Encounter, $this> */
    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    /** @return BelongsTo<User, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    /** @return HasMany<ConsultationAddendum, $this> */
    public function addenda(): HasMany
    {
        return $this->hasMany(ConsultationAddendum::class)->orderBy('id');
    }
}
