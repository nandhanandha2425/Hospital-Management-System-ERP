<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\TokenCounterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-doctor, per-day token sequence, row-locked by the check-in service.
 * Deliberately not branch-scoped (it is a system counter); the service must
 * filter by doctor_id and token_date, and writes branch_id on creation.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $doctor_id
 * @property CarbonImmutable $token_date
 * @property int $last_no
 */
class TokenCounter extends Model
{
    /** @use HasFactory<TokenCounterFactory> */
    use HasFactory;

    protected $fillable = ['branch_id', 'doctor_id', 'token_date', 'last_no'];

    protected function casts(): array
    {
        return [
            'token_date' => 'immutable_date',
            'last_no' => 'integer',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }
}
