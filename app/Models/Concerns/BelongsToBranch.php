<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\Rbac\BranchContext;
use App\Services\Rbac\BranchScopeViolation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * For every domain table carrying `branch_id`:
 *
 * - reads are limited to the authenticated user's branches (BranchScope), so
 *   another branch's row is "not found" (404 via route-model binding), never 403;
 * - on create, a missing branch_id is filled with the user's acting branch;
 * - an authenticated user can never write a row into a branch they are not in.
 *
 * @mixin Model
 */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope(new BranchScope);

        static::creating(function (Model $model) {
            $user = Auth::user();

            if ($model->getAttribute('branch_id') === null && $user instanceof User) {
                $model->setAttribute('branch_id', app(BranchContext::class)->currentBranchId($user));
            }

            if ($model->getAttribute('branch_id') === null) {
                throw new BranchScopeViolation('A branch_id is required: the user has no active branch.');
            }
        });

        static::saving(function (Model $model) {
            $user = Auth::user();

            if ($user instanceof User && $model->isDirty('branch_id')
                && ! $user->belongsToBranch((int) $model->getAttribute('branch_id'))) {
                throw new BranchScopeViolation('Cannot write a record into a branch you do not belong to.');
            }
        });
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Bypass branch scoping. System jobs and reports only; never with user input.
     *
     * @return Builder<static>
     */
    public static function acrossBranches(): Builder
    {
        return static::withoutGlobalScope(BranchScope::class);
    }
}
