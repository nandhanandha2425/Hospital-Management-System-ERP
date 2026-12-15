<?php

namespace App\Console\Commands;

use App\Services\Rbac\PermissionSynchronizer;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Mirror config/permissions.php into the roles/permissions tables.
 * Run after every deploy that changes the config. `--check` only reports drift.
 */
class PermissionsSync extends Command
{
    protected $signature = 'permissions:sync {--check : Report drift and exit 1 instead of writing}';

    protected $description = 'Sync roles, bundles and permissions from config/permissions.php into the database';

    public function handle(PermissionSynchronizer $synchronizer): int
    {
        if ($this->option('check')) {
            $drift = $synchronizer->drift();

            foreach ($drift as $problem) {
                $this->error($problem);
            }

            if ($drift === []) {
                $this->info('Roles and permissions match config/permissions.php.');
            }

            return $drift === [] ? self::SUCCESS : self::FAILURE;
        }

        try {
            $result = $synchronizer->sync();
        } catch (InvalidArgumentException $e) {
            $this->error('config/permissions.php is invalid: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Synced {$result['permissions']} permissions and {$result['roles']} roles/bundles.");

        foreach ($result['removed_permissions'] as $name) {
            $this->warn("Removed permission no longer in config: {$name}");
        }
        foreach ($result['removed_roles'] as $name) {
            $this->warn("Removed role no longer in config (its assignments were dropped): {$name}");
        }

        return self::SUCCESS;
    }
}
