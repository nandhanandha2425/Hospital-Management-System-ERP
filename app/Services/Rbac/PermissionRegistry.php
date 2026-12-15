<?php

namespace App\Services\Rbac;

use InvalidArgumentException;

/**
 * Read-only view of config/permissions.php, the single source of truth for
 * roles, bundles and permissions. Enforcement always goes through here, so a
 * stale roles/permissions table can never grant anything.
 */
class PermissionRegistry
{
    /** @return list<string> */
    public function permissions(): array
    {
        return array_keys((array) config('permissions.permissions', []));
    }

    public function description(string $permission): ?string
    {
        return config('permissions.permissions')[$permission] ?? null;
    }

    public function isPermission(string $name): bool
    {
        return array_key_exists($name, (array) config('permissions.permissions', []));
    }

    /** @return array<string, array{label: string, home: string|null, permissions: list<string>}> */
    public function roles(): array
    {
        return (array) config('permissions.roles', []);
    }

    /** @return array<string, array{label: string, requires: string, permissions: list<string>}> */
    public function bundles(): array
    {
        return (array) config('permissions.bundles', []);
    }

    /** @return list<string> */
    public function roleNames(): array
    {
        return array_keys($this->roles());
    }

    /** @return list<string> */
    public function bundleNames(): array
    {
        return array_keys($this->bundles());
    }

    public function isRole(string $name): bool
    {
        return array_key_exists($name, $this->roles());
    }

    public function isBundle(string $name): bool
    {
        return array_key_exists($name, $this->bundles());
    }

    public function label(string $name): string
    {
        return $this->roles()[$name]['label'] ?? $this->bundles()[$name]['label'] ?? $name;
    }

    /** The base role a bundle needs, or null for login roles / unknown names. */
    public function requiredRole(string $bundle): ?string
    {
        return $this->bundles()[$bundle]['requires'] ?? null;
    }

    /** Named route of a role's home dashboard, or null for the generic dashboard. */
    public function home(string $role): ?string
    {
        return $this->roles()[$role]['home'] ?? null;
    }

    /** @return list<string> */
    public function permissionsForRole(string $name): array
    {
        return array_values($this->roles()[$name]['permissions'] ?? $this->bundles()[$name]['permissions'] ?? []);
    }

    /**
     * Effective permissions for a set of held role/bundle names: the union of
     * every known login role's permissions, plus each bundle whose required
     * role is also held. Unknown names grant nothing.
     *
     * @param  iterable<string>  $held
     * @return array<string, true>
     */
    public function effectivePermissions(iterable $held): array
    {
        $held = array_flip(is_array($held) ? $held : iterator_to_array($held, false));
        $granted = [];

        foreach ($this->roles() as $role => $definition) {
            if (isset($held[$role])) {
                foreach ($definition['permissions'] as $permission) {
                    $granted[$permission] = true;
                }
            }
        }

        foreach ($this->bundles() as $bundle => $definition) {
            if (isset($held[$bundle], $held[$definition['requires']])) {
                foreach ($definition['permissions'] as $permission) {
                    $granted[$permission] = true;
                }
            }
        }

        return $granted;
    }

    /**
     * Fail loudly on a malformed config: unknown permission names, bundles
     * built on unknown roles, or names that collide.
     *
     * @throws InvalidArgumentException
     */
    public function validate(): void
    {
        $pattern = '/^[a-z][a-z_]*(\.[a-z][a-z_]*)+$/';

        foreach ($this->permissions() as $permission) {
            if (! preg_match($pattern, $permission)) {
                throw new InvalidArgumentException("Permission '{$permission}' must be a lower-case module.action name.");
            }
        }

        if ($collisions = array_intersect($this->roleNames(), $this->bundleNames())) {
            throw new InvalidArgumentException('Names used as both role and bundle: '.implode(', ', $collisions));
        }

        foreach ([...$this->roles(), ...$this->bundles()] as $name => $definition) {
            if (! preg_match('/^[a-z][a-z_]*$/', (string) $name)) {
                throw new InvalidArgumentException("Role name '{$name}' must be lower-case snake_case.");
            }

            foreach ($definition['permissions'] ?? [] as $permission) {
                if (! $this->isPermission($permission)) {
                    throw new InvalidArgumentException("Role '{$name}' grants unknown permission '{$permission}'.");
                }
            }
        }

        foreach ($this->bundles() as $name => $definition) {
            if (! $this->isRole($definition['requires'] ?? '')) {
                throw new InvalidArgumentException("Bundle '{$name}' requires unknown role '".($definition['requires'] ?? '')."'.");
            }
        }
    }
}
