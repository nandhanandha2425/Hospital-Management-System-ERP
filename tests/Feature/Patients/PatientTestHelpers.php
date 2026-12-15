<?php

// Shared helpers for the patients tests. SYNTHETIC data only (90000xxxxx mobiles, invented names).

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use App\Services\Patients\DuplicateDecision;
use App\Services\Patients\PatientRegistrationService;

if (! function_exists('patientBranch')) {
    function patientBranch(string $code = 'BR1'): Branch
    {
        return Branch::query()->firstOrCreate(['code' => $code], ['name' => 'Branch '.$code, 'is_active' => true]);
    }

    function staff(string $role, ?Branch $branch = null): User
    {
        return User::factory()->withRoles($role)->inBranch($branch ?? patientBranch())->create();
    }

    /** @return array<string, mixed> */
    function patientData(array $overrides = []): array
    {
        return [
            'name' => 'Ramesh Sharma',
            'gender' => 'male',
            'dob' => '1985-04-12',
            'mobile' => '9000012345',
            ...$overrides,
        ];
    }

    function registerAs(User $user, array $overrides = [], ?DuplicateDecision $decision = null): Patient
    {
        test()->actingAs($user);

        return app(PatientRegistrationService::class)->register(patientData($overrides), $user, $decision);
    }

    /** Every audit row's reason + metadata, as one string, for "contains no PII" checks. */
    function auditText(): string
    {
        return AuditLog::query()->get()
            ->map(fn (AuditLog $l) => $l->action.' '.$l->reason.' '.json_encode($l->metadata))
            ->implode("\n");
    }
}
