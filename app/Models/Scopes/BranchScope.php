<?php

namespace App\Models\Scopes;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Limits branch-owned rows to the authenticated user's active branches.
 *
 * - Authenticated user: `branch_id IN (user's active branches)`; none -> no rows.
 * - No user in an HTTP request: no rows (fail closed).
 * - No user on the CLI (scheduler, queue worker, seeders): unscoped, because
 *   system jobs work across branches and must set branch_id explicitly.
 */
class BranchScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();
        $column = $model->qualifyColumn('branch_id');

        if ($user instanceof User) {
            $builder->whereIn($column, $user->branchIds());

            return;
        }

        if ($user === null && app()->runningInConsole()) {
            return;
        }

        $builder->whereRaw('1 = 0');
    }
}
