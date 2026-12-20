<?php

namespace App\Models;

use App\Enums\Gender;
use App\Models\Concerns\BelongsToBranch;
use Carbon\CarbonImmutable;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A registered patient. Never soft-deleted and never hard-deleted: duplicates
 * are linked (`duplicate_of_patient_id`) or merged (`merged_into_id`).
 *
 * `abha_id` uses the `encrypted` cast, so it is NOT searchable or indexable.
 * `uhid`, `name_normalized`, `name_phonetic` and `dedup_key` are written by the
 * patients service only.
 *
 * @property int $id
 * @property int $branch_id
 * @property string $uhid
 * @property string $name
 * @property string $name_normalized
 * @property string|null $name_phonetic
 * @property CarbonImmutable|null $dob
 * @property int|null $age_years_approx
 * @property Gender $gender
 * @property string $mobile
 * @property string|null $guardian_name
 * @property string|null $guardian_relation
 * @property string|null $abha_id
 * @property string|null $dedup_key
 * @property int|null $duplicate_of_patient_id
 * @property string|null $duplicate_override_reason
 * @property int|null $merged_into_id
 * @property int|null $created_by null when the patient registered online
 * @property string $registered_via staff|patient_portal
 */
class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'uhid',
        'name',
        'name_normalized',
        'name_phonetic',
        'dob',
        'age_years_approx',
        'gender',
        'mobile',
        'guardian_name',
        'guardian_relation',
        'abha_id',
        'dedup_key',
        'duplicate_of_patient_id',
        'duplicate_override_reason',
        'merged_into_id',
        'created_by',
        'registered_via',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['registered_via' => 'staff'];

    /** @var list<string> */
    protected $hidden = ['abha_id', 'dedup_key'];

    protected function casts(): array
    {
        return [
            'dob' => 'immutable_date',
            'age_years_approx' => 'integer',
            'gender' => Gender::class,
            'abha_id' => 'encrypted',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Patient, $this> */
    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_patient_id');
    }

    /** @return HasMany<Patient, $this> */
    public function duplicates(): HasMany
    {
        return $this->hasMany(self::class, 'duplicate_of_patient_id');
    }

    /** @return BelongsTo<Patient, $this> */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    /** @return HasMany<Patient, $this> */
    public function mergedFrom(): HasMany
    {
        return $this->hasMany(self::class, 'merged_into_id');
    }

    /** @return HasMany<Appointment, $this> */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    /** @return HasMany<Encounter, $this> */
    public function encounters(): HasMany
    {
        return $this->hasMany(Encounter::class);
    }

    /** @return HasMany<Vital, $this> */
    public function vitals(): HasMany
    {
        return $this->hasMany(Vital::class);
    }
}
