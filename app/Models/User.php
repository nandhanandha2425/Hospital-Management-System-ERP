<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\Rbac\PermissionRegistry;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $staff_id
 * @property int|null $department_id Doctor specialty; only meaningful for the doctor role.
 * @property bool $is_active
 * @property bool $must_change_password
 * @property Carbon|null $password_changed_at
 * @property string|null $two_factor_secret
 * @property list<string>|null $two_factor_recovery_codes Hashed codes, never plain text.
 * @property Carbon|null $two_factor_confirmed_at
 * @property int|null $two_factor_last_step
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable. `is_active` is deliberately
     * not fillable: only the admin user controller changes it.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'staff_id',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /** Roles AND bundles held. @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)->withTimestamps();
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsToMany<Branch, $this> */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class)->withTimestamps();
    }

    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }

    /**
     * Names of every role and bundle the user holds.
     *
     * @return list<string>
     */
    public function roleNames(): array
    {
        return $this->roles->pluck('name')->values()->all();
    }

    /**
     * Held login roles (no bundles), in config order.
     *
     * @return list<string>
     */
    public function loginRoles(): array
    {
        return array_values(array_intersect(app(PermissionRegistry::class)->roleNames(), $this->roleNames()));
    }

    public function hasRole(string $name): bool
    {
        return in_array($name, $this->roleNames(), true);
    }

    /**
     * Effective permissions: the union over held roles plus valid bundles.
     * A deactivated user has none.
     *
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return array_keys($this->effectivePermissions());
    }

    public function hasPermission(string $permission): bool
    {
        return isset($this->effectivePermissions()[$permission]);
    }

    /**
     * IDs of the active branches this user may act in.
     *
     * @return list<int>
     */
    public function branchIds(): array
    {
        return $this->branches
            ->filter(fn (Branch $branch) => $branch->is_active)
            ->map(fn (Branch $branch) => (int) $branch->id)
            ->values()
            ->all();
    }

    public function belongsToBranch(?int $branchId): bool
    {
        return $branchId !== null && in_array($branchId, $this->branchIds(), true);
    }

    /**
     * Replace the user's roles and bundles. Unknown names, and bundles whose
     * base role is not also assigned, are rejected.
     *
     * @param  list<string>  $names
     * @return array{added: list<string>, removed: list<string>}
     *
     * @throws InvalidArgumentException
     */
    public function syncRoles(array $names): array
    {
        $registry = app(PermissionRegistry::class);
        $names = array_values(array_unique($names));

        foreach ($names as $name) {
            if (! $registry->isRole($name) && ! $registry->isBundle($name)) {
                throw new InvalidArgumentException("Unknown role '{$name}'.");
            }
            if ($registry->isBundle($name) && ! in_array($registry->requiredRole($name), $names, true)) {
                throw new InvalidArgumentException("'{$name}' requires the '{$registry->requiredRole($name)}' role.");
            }
        }

        $before = $this->roleNames();
        $roles = Role::query()->whereIn('name', $names)->pluck('id', 'name');

        if ($missing = array_diff($names, $roles->keys()->all())) {
            throw new InvalidArgumentException('Roles not synced yet (run permissions:sync): '.implode(', ', $missing));
        }

        $this->roles()->sync($roles->values()->all());
        $this->unsetRelation('roles');

        return [
            'added' => array_values(array_diff($names, $before)),
            'removed' => array_values(array_diff($before, $names)),
        ];
    }

    /** @param list<int> $branchIds */
    public function syncBranches(array $branchIds): void
    {
        $this->branches()->sync($branchIds);
        $this->unsetRelation('branches');
    }

    /** Doctors, billing staff and admins must use 2FA (see EnforceAccountSecurity). */
    public function requiresTwoFactor(): bool
    {
        return array_intersect((array) config('permissions.two_factor_roles', []), $this->roleNames()) !== [];
    }

    /** True once the user has proved their authenticator app works (enrolment confirmed). */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /** @return array<string, true> */
    private function effectivePermissions(): array
    {
        if (! $this->isActive()) {
            return [];
        }

        // Computed from config on every call (cheap): never stale after a role change.
        return app(PermissionRegistry::class)->effectivePermissions($this->roleNames());
    }
}
