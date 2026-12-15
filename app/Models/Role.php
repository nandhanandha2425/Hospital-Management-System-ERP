<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A login role (type=role) or an extra permission bundle (type=bundle).
 * Rows mirror config/permissions.php; grants are read from the config.
 *
 * @property int $id
 * @property string $name
 * @property string $label
 * @property string $type
 * @property string|null $requires
 */
class Role extends Model
{
    public const TYPE_ROLE = 'role';

    public const TYPE_BUNDLE = 'bundle';

    protected $fillable = ['name', 'label', 'type', 'requires'];

    /** @return BelongsToMany<Permission, $this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function isBundle(): bool
    {
        return $this->type === self::TYPE_BUNDLE;
    }

    /** @param Builder<Role> $query */
    public function scopeLoginRoles(Builder $query): void
    {
        $query->where('type', self::TYPE_ROLE);
    }

    /** @param Builder<Role> $query */
    public function scopeBundles(Builder $query): void
    {
        $query->where('type', self::TYPE_BUNDLE);
    }
}
