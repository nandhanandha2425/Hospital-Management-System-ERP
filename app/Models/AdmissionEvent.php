<?php

namespace App\Models;

use App\Enums\AdmissionEventType;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Exceptions\ImmutableRecordException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The history of an admission: admitted, transferred, discharged. Append-only:
 * a row is never changed or deleted. (Raw query-builder writes bypass this
 * guard, so do not use them on this table.)
 *
 * @property int $id
 * @property int $branch_id
 * @property int $admission_id
 * @property AdmissionEventType $type
 * @property int|null $from_bed_id
 * @property int|null $to_bed_id
 * @property string|null $reason
 * @property int $performed_by
 * @property CarbonImmutable $occurred_at
 */
class AdmissionEvent extends Model
{
    use BelongsToBranch;

    protected $fillable = ['branch_id', 'admission_id', 'type', 'from_bed_id', 'to_bed_id', 'reason', 'performed_by', 'occurred_at'];

    protected function casts(): array
    {
        return [
            'type' => AdmissionEventType::class,
            'occurred_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw ImmutableRecordException::appendOnly('Admission history', 'update'));
        static::deleting(fn () => throw ImmutableRecordException::appendOnly('Admission history', 'delete'));
    }

    /** @return BelongsTo<Admission, $this> */
    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class);
    }

    /** @return BelongsTo<Bed, $this> */
    public function fromBed(): BelongsTo
    {
        return $this->belongsTo(Bed::class, 'from_bed_id');
    }

    /** @return BelongsTo<Bed, $this> */
    public function toBed(): BelongsTo
    {
        return $this->belongsTo(Bed::class, 'to_bed_id');
    }

    /** @return BelongsTo<User, $this> */
    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
