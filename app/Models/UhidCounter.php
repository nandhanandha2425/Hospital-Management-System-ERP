<?php

namespace App\Models;

use Database\Factories\UhidCounterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-branch UHID sequence. The UHID service reads it inside a transaction
 * with a row lock (lockForUpdate) and increments `last_number`. Numbers are
 * never reused. Deliberately not branch-scoped: the service runs for the
 * branch it is told to, and must always filter by branch_id explicitly.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $last_number
 */
class UhidCounter extends Model
{
    /** @use HasFactory<UhidCounterFactory> */
    use HasFactory;

    protected $fillable = ['branch_id', 'last_number'];

    protected function casts(): array
    {
        return ['last_number' => 'integer'];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
