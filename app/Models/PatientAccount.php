<?php

namespace App\Models;

use App\Enums\Gender;
use App\Enums\PatientLinkStatus;
use Carbon\CarbonImmutable;
use Database\Factories\PatientAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A patient's own login to the patient portal (guard `patient`).
 *
 * Not a staff account: no roles, no password, no branch membership. The mobile
 * number is verified by a one-time SMS code at every sign-in. What the account
 * may see is decided only by its ACTIVE links to patient records
 * ({@see PatientAccountLink}); a shared mobile number never links records.
 *
 * @property int $id
 * @property string $mobile
 * @property CarbonImmutable $mobile_verified_at
 * @property string $name
 * @property CarbonImmutable $dob
 * @property Gender $gender
 * @property string $status active|suspended
 * @property CarbonImmutable|null $last_login_at
 */
class PatientAccount extends Authenticatable
{
    /** @use HasFactory<PatientAccountFactory> */
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    protected $fillable = ['mobile', 'mobile_verified_at', 'name', 'dob', 'gender', 'status', 'last_login_at'];

    /** Never serialise identity fields into a page by accident: pages build their own props. */
    protected $hidden = ['mobile', 'dob', 'name', 'gender'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::STATUS_ACTIVE];

    protected function casts(): array
    {
        return [
            'mobile_verified_at' => 'immutable_datetime',
            'dob' => 'immutable_date',
            'gender' => Gender::class,
            'last_login_at' => 'immutable_datetime',
        ];
    }

    /** No "remember me" for patients: there is no remember_token column. */
    public function getRememberTokenName(): string
    {
        return '';
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** @return HasMany<PatientAccountLink, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(PatientAccountLink::class)->withoutGlobalScopes();
    }

    /**
     * IDs of the patient records this account may see (active links only).
     * Every portal query filters on this list.
     *
     * @return list<int>
     */
    public function ownedPatientIds(): array
    {
        return PatientAccountLink::acrossBranches()
            ->where('patient_account_id', $this->id)
            ->where('status', PatientLinkStatus::Active->value)
            ->whereNotNull('patient_id')
            ->pluck('patient_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
