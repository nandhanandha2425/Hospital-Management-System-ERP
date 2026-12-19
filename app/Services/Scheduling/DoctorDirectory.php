<?php

namespace App\Services\Scheduling;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Active doctors (role `doctor`) working in a set of branches. */
class DoctorDirectory
{
    /**
     * @param  list<int>  $branchIds
     * @return Builder<User>
     */
    public function query(array $branchIds): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('roles.name', 'doctor'))
            ->whereHas('branches', fn ($q) => $q->whereIn('branches.id', $branchIds === [] ? [0] : $branchIds));
    }

    /**
     * @param  list<int>  $branchIds
     * @return Collection<int, User>
     */
    public function list(array $branchIds): Collection
    {
        return $this->query($branchIds)->with('department:id,name')->orderBy('name')->get(['users.id', 'users.name', 'users.department_id']);
    }

    /** @param list<int> $branchIds */
    public function find(array $branchIds, int $doctorId): ?User
    {
        return $this->query($branchIds)->whereKey($doctorId)->first();
    }

    /** @return array{id: string, name: string, department: string, department_id: string|null} the UI's DoctorOption */
    public static function option(User $doctor): array
    {
        return [
            'id' => (string) $doctor->id,
            'name' => $doctor->name,
            'department' => (string) ($doctor->department?->name ?? ''),
            'department_id' => $doctor->department_id === null ? null : (string) $doctor->department_id,
        ];
    }
}
