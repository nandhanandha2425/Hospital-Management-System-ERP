<?php

namespace App\Policies;

use App\Models\MedicineBatch;
use App\Models\User;

/** Pharmacy stock: view (any stock user), receive (manage), adjust and write off (head pharmacist). Branch-scoped. */
class MedicineBatchPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'pharmacy.stock.view');
    }

    public function view(User $user, MedicineBatch $batch): bool
    {
        return $this->allows($user, 'pharmacy.stock.view', $batch);
    }

    public function receive(User $user): bool
    {
        return $this->allows($user, 'pharmacy.stock.manage');
    }

    public function adjust(User $user, MedicineBatch $batch): bool
    {
        return $this->allows($user, 'pharmacy.stock.adjust', $batch);
    }
}
