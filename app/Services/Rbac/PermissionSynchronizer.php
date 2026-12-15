<?php

namespace App\Services\Rbac;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\DB;

/**
 * Mirrors config/permissions.php into the roles / permissions /
 * permission_role tables. Idempotent. Rows for names that were removed from
 * the config are deleted (with their assignments) so the mirror never shows
 * a grant the config does not make.
 */
class PermissionSynchronizer
{
    public function __construct(private readonly PermissionRegistry $registry) {}

    /**
     * @return array{permissions: int, roles: int, removed_permissions: list<string>, removed_roles: list<string>}
     */
    public function sync(): array
    {
        $this->registry->validate();

        return DB::transaction(function () {
            $permissionIds = [];
            foreach ($this->registry->permissions() as $name) {
                $permission = Permission::query()->updateOrCreate(['name' => $name], [
                    'description' => $this->registry->description($name),
                ]);
                $permissionIds[$name] = $permission->id;
            }

            $definitions = [];
            foreach ($this->registry->roleNames() as $name) {
                $definitions[$name] = ['type' => Role::TYPE_ROLE, 'requires' => null];
            }
            foreach ($this->registry->bundleNames() as $name) {
                $definitions[$name] = ['type' => Role::TYPE_BUNDLE, 'requires' => $this->registry->requiredRole($name)];
            }

            foreach ($definitions as $name => $attributes) {
                $role = Role::query()->updateOrCreate(['name' => $name], [
                    'label' => $this->registry->label($name),
                    ...$attributes,
                ]);

                $role->permissions()->sync(array_map(
                    fn (string $permission) => $permissionIds[$permission],
                    $this->registry->permissionsForRole($name),
                ));
            }

            $removedPermissions = Permission::query()->whereNotIn('name', array_keys($permissionIds))->pluck('name')->all();
            Permission::query()->whereIn('name', $removedPermissions)->delete();

            $removedRoles = Role::query()->whereNotIn('name', array_keys($definitions))->pluck('name')->all();
            Role::query()->whereIn('name', $removedRoles)->delete();

            return [
                'permissions' => count($permissionIds),
                'roles' => count($definitions),
                'removed_permissions' => $removedPermissions,
                'removed_roles' => $removedRoles,
            ];
        });
    }

    /**
     * Differences between the config and the tables, empty when in sync.
     *
     * @return list<string>
     */
    public function drift(): array
    {
        $problems = [];

        $stored = Permission::query()->pluck('name')->all();
        foreach (array_diff($this->registry->permissions(), $stored) as $missing) {
            $problems[] = "permission missing: {$missing}";
        }
        foreach (array_diff($stored, $this->registry->permissions()) as $extra) {
            $problems[] = "permission not in config: {$extra}";
        }

        $roles = Role::query()->with('permissions:id,name')->get()->keyBy('name');
        foreach ([...$this->registry->roleNames(), ...$this->registry->bundleNames()] as $name) {
            $role = $roles->get($name);
            if ($role === null) {
                $problems[] = "role missing: {$name}";

                continue;
            }

            $expected = $this->registry->permissionsForRole($name);
            $actual = $role->permissions->pluck('name')->all();
            sort($expected);
            sort($actual);
            if ($expected !== $actual) {
                $problems[] = "role permissions differ: {$name}";
            }
        }
        foreach ($roles->keys()->diff([...$this->registry->roleNames(), ...$this->registry->bundleNames()]) as $extra) {
            $problems[] = "role not in config: {$extra}";
        }

        return $problems;
    }
}
