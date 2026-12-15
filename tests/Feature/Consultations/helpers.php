<?php

use App\Enums\EncounterStatus;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\User;
use App\Services\Opd\OpdClock;

/**
 * Shared fixtures for the consultations and vitals tests (synthetic data only).
 *
 * @return array<string, mixed>
 */
function clinicWorld(): array
{
    $branch = Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main', 'is_active' => true]);
    $staff = fn (string $role) => User::factory()->withRoles($role)->inBranch($branch)->create();

    $doctor = $staff('doctor');

    return [
        'branch' => $branch,
        'doctor' => $doctor,
        'otherDoctor' => $staff('doctor'),
        'nurse' => $staff('nurse'),
        'reception' => $staff('receptionist'),
        'admin' => $staff('admin'),
        'billing' => $staff('billing'),
        'encounter' => Encounter::factory()->create([
            'branch_id' => $branch->id,
            'doctor_id' => $doctor->id,
            'status' => EncounterStatus::Waiting,
            'token_date' => app(OpdClock::class)->today(),
        ]),
    ];
}

/** @return array<string, int|float> a valid, complete adult reading set */
function validVitals(array $override = []): array
{
    return array_merge([
        'systolic' => 120,
        'diastolic' => 80,
        'pulse' => 72,
        'temperature_c' => 36.8,
        'weight_kg' => 70.5,
        'height_cm' => 172,
        'spo2' => 98,
    ], $override);
}
