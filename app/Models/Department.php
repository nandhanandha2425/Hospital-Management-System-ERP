<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A doctor specialty / department. Hospital-wide (not per branch).
 *
 * @property int $id
 * @property string $name
 */
class Department extends Model
{
    /** @var list<string> */
    protected $fillable = ['name'];

    /** @return HasMany<User, $this> */
    public function doctors(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
