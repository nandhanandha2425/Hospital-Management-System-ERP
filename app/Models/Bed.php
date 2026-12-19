<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Database\Factories\BedFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bed. `occupied_by_admission_id` is the single source of truth for
 * occupancy: NULL means free, otherwise the admission lying in it. The column
 * is UNIQUE, so the database itself refuses a second patient in the same bed.
 * Only AdmissionService changes it (inside a transaction, with the bed row locked).
 *
 * @property int $id
 * @property int $branch_id
 * @property int $ward_id
 * @property string $code
 * @property bool $is_active
 * @property int|null $occupied_by_admission_id
 */
class Bed extends Model
{
    /** @use HasFactory<BedFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = ['branch_id', 'ward_id', 'code', 'is_active', 'occupied_by_admission_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<Ward, $this> */
    public function ward(): BelongsTo
    {
        return $this->belongsTo(Ward::class);
    }

    /** @return BelongsTo<Admission, $this> */
    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class, 'occupied_by_admission_id');
    }

    public function isAvailable(): bool
    {
        return $this->is_active && $this->occupied_by_admission_id === null;
    }

    /** "General Ward / G-01": ward and bed, never patient data. */
    public function label(): string
    {
        return ($this->relationLoaded('ward') && $this->ward ? $this->ward->name.' / ' : '').$this->code;
    }
}
