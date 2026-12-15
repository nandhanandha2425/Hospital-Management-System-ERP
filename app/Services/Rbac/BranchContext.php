<?php

namespace App\Services\Rbac;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Which branches the current user may see, and which one they act in.
 *
 * The acting branch is the session's `branch_id` when the user belongs to it,
 * otherwise the user's first active branch. A user with no active branch
 * acts in none and sees no branch-scoped rows.
 */
class BranchContext
{
    public const SESSION_KEY = 'branch_id';

    public function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    /** @return list<int> */
    public function branchIds(?User $user = null): array
    {
        return ($user ?? $this->user())?->branchIds() ?? [];
    }

    public function currentBranchId(?User $user = null, ?Request $request = null): ?int
    {
        $user ??= $this->user();
        if ($user === null) {
            return null;
        }

        $request ??= app()->bound('request') ? app('request') : null;
        $chosen = $request?->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;

        if (is_numeric($chosen) && $user->belongsToBranch((int) $chosen)) {
            return (int) $chosen;
        }

        return $user->branchIds()[0] ?? null;
    }
}
