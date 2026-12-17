<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Database\Factories\PrescriptionItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a prescription. Medicine name/strength/form are snapshots. */
class PrescriptionItem extends Model
{
    /** @use HasFactory<PrescriptionItemFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'prescription_id',
        'medicine_id',
        'medicine_name',
        'strength',
        'form',
        'dose',
        'frequency',
        'duration_days',
        'route',
        'instructions',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'duration_days' => 'integer',
            'position' => 'integer',
        ];
    }

    /** @return BelongsTo<Prescription, $this> */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    /** @return BelongsTo<Medicine, $this> */
    public function medicine(): BelongsTo
    {
        return $this->belongsTo(Medicine::class);
    }
}
