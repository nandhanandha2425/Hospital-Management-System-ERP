<?php

namespace App\Services\Opd;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Active doctors at the given branches. (The scheduling module owns the public
 * `GET /doctors` JSON; this is the OPD module's own server-side lookup.)
 */
class DoctorDirectory
{
    /**
     * @param  list<int>  $branchIds
     * @return Collection<int, User>
     */
    public function atBranches(array $branchIds): Collection
    {
        return $this->query($branchIds)->orderBy('name')->get();
    }

    /** @param  list<int>  $branchIds */
    public function find(int $id, array $branchIds): ?User
    {
        return $this->query($branchIds)->whereKey($id)->first();
    }

    /**
     * @param  list<int>  $branchIds
     * @return Builder<User>
     */
    private function query(array $branchIds): Builder
    {
        return User::query()
            ->with('department:id,name')
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $q) => $q->where('name', 'doctor'))
            ->whereHas('branches', fn (Builder $q) => $q->whereIn('branches.id', $branchIds === [] ? [0] : $branchIds));
    }
}
