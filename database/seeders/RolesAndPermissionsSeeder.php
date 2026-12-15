<?php

namespace Database\Seeders;

use App\Services\Rbac\PermissionSynchronizer;
use Illuminate\Database\Seeder;

/** Mirrors config/permissions.php into the DB. Safe in production (same as `permissions:sync`). */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(PermissionSynchronizer $synchronizer): void
    {
        $result = $synchronizer->sync();

        $this->command?->info("Synced {$result['permissions']} permissions and {$result['roles']} roles/bundles.");
    }
}
