<?php

namespace Tests\Feature\Inpatient;

use App\Models\Admission;
use App\Models\Bed;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use App\Models\Ward;
use App\Services\Inpatient\AdmissionService;

/** Shared setup for the in-patient tests. Synthetic data only. */
trait InpatientFixtures
{
    public Branch $branch;

    public Ward $ward;

    public function setUpInpatient(): void
    {
        $this->branch = Branch::query()->create(['name' => 'Main', 'code' => 'BR1']);
        $this->ward = Ward::factory()->create(['branch_id' => $this->branch->id, 'name' => 'General Ward']);
    }

    public function staff(string $role, ?Branch $branch = null): User
    {
        return User::factory()->withRoles($role)->inBranch($branch ?? $this->branch)->create();
    }

    public function patient(array $attrs = []): Patient
    {
        return Patient::factory()->create(['branch_id' => $this->branch->id] + $attrs);
    }

    public function bed(string $code = 'G-01', array $attrs = []): Bed
    {
        return Bed::factory()->create(['branch_id' => $this->branch->id, 'ward_id' => $this->ward->id, 'code' => $code] + $attrs);
    }

    public function otherBranch(): Branch
    {
        return Branch::query()->firstOrCreate(['code' => 'BR2'], ['name' => 'Second']);
    }

    /** Admit a fresh patient into $bed as reception. */
    public function admitInto(Bed $bed): Admission
    {
        return app(AdmissionService::class)
            ->admit($this->patient(), $bed->id, $this->staff('receptionist'), null, 'Fever and breathlessness');
    }
}
