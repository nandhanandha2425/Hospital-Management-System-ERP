<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Carbon\CarbonImmutable;
use Database\Factories\DoctorScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recurring weekly working window for a doctor. `weekday` is 0 (Sunday) to
 * 6 (Saturday). `start_time`/`end_time` are 'H:i:s' strings in UTC.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $doctor_id
 * @property int $weekday
 * @property string $start_time
 * @property string $end_time
 * @property int $slot_minutes
 * @property CarbonImmutable|null $valid_from
 * @property CarbonImmutable|null $valid_to
 * @property bool $is_active
 */
class DoctorSchedule extends Model
{
    /** @use HasFactory<DoctorScheduleFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'doctor_id',
        'weekday',
        'start_time',
        'end_time',
        'slot_minutes',
        'valid_from',
        'valid_to',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'slot_minutes' => 'integer',
            'valid_from' => 'immutable_date',
            'valid_to' => 'immutable_date',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }
}
