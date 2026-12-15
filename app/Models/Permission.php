<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Mirror of a `module.action` name from config/permissions.php.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 */
class Permission extends Model
{
    protected $fillable = ['name', 'description'];

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }
}
