<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time sign-in code sent by SMS. Only an HMAC of the code is stored.
 * A newer code for the same mobile replaces older ones (they are consumed).
 *
 * @property int $id
 * @property string $mobile
 * @property string $code_hash
 * @property CarbonImmutable $expires_at
 * @property int $attempts
 * @property CarbonImmutable|null $consumed_at
 * @property CarbonImmutable $created_at
 */
class PatientLoginCode extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['mobile', 'code_hash', 'expires_at', 'attempts', 'consumed_at'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }

    /** Codes older than a day carry no value; `model:prune` removes them. */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDay());
    }
}
