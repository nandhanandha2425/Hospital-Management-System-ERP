<?php

namespace App\Providers;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Rbac\BranchContext;
use App\Services\Rbac\PermissionRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Wires RBAC and branch scope. Kept separate from AppServiceProvider so
 * parallel work on shared files stays conflict-free.
 *
 * - One Gate per permission in config/permissions.php, so
 *   `->middleware('can:patients.create')`, `$user->can('patients.create')`
 *   and `Gate::authorize('patients.view', $patient)` all work. When a model
 *   with a branch_id is passed, the Gate also requires that branch.
 * - No Gate::before: nobody, admin included, bypasses the matrix.
 */
final class RbacServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PermissionRegistry::class);
        $this->app->singleton(BranchContext::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('role', EnsureUserHasRole::class);

        foreach ($this->app->make(PermissionRegistry::class)->permissions() as $permission) {
            Gate::define($permission, function (User $user, mixed ...$arguments) use ($permission): bool {
                if (! $user->hasPermission($permission)) {
                    return false;
                }

                foreach ($arguments as $argument) {
                    if ($argument instanceof Model && $argument->getAttribute('branch_id') !== null
                        && ! $user->belongsToBranch((int) $argument->getAttribute('branch_id'))) {
                        return false;
                    }
                }

                return true;
            });
        }

        AuditLogger::resolveBranchUsing(function (?Request $request, mixed $user): ?int {
            return $user instanceof User
                ? $this->app->make(BranchContext::class)->currentBranchId($user, $request)
                : null;
        });
    }
}
