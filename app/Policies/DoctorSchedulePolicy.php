<?php

namespace App\Policies;

use App\Models\DoctorSchedule;
use App\Models\User;

/** Schedule administration needs `users.manage` and a schedule in one of the user's branches. */
class DoctorSchedulePolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'users.manage');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'users.manage');
    }

    public function update(User $user, DoctorSchedule $schedule): bool
    {
        return $this->allows($user, 'users.manage', $schedule);
    }

    public function deactivate(User $user, DoctorSchedule $schedule): bool
    {
        return $this->allows($user, 'users.manage', $schedule);
    }
}
