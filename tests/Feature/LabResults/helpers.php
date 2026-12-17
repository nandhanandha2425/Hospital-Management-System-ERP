<?php

use App\Enums\LabItemStatus;
use App\Models\Branch;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Shared fixtures for the lab results tests (synthetic data only). Items are
 * created already `received` with the factories: the lab-orders workstream
 * owns the ordered -> collected -> received transitions.
 *
 * @return array<string, mixed>
 */
function labWorld(): array
{
    $branch = Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main', 'is_active' => true]);
    $staff = fn (string ...$roles) => User::factory()->withRoles(...$roles)->inBranch($branch)->create();

    $doctor = $staff('doctor');
    $encounter = Encounter::factory()->create(['branch_id' => $branch->id, 'doctor_id' => $doctor->id]);
    $consultation = Consultation::factory()->create(['branch_id' => $branch->id, 'encounter_id' => $encounter->id, 'doctor_id' => $doctor->id]);

    return [
        'branch' => $branch,
        'doctor' => $doctor,
        'otherDoctor' => $staff('doctor'),
        'tech' => $staff('lab_technician'),
        'senior' => $staff('lab_technician', 'senior_lab_technician'),
        'senior2' => $staff('lab_technician', 'senior_lab_technician'),
        'nurse' => $staff('nurse'),
        'reception' => $staff('receptionist'),
        'billing' => $staff('billing'),
        'pharmacist' => $staff('pharmacist'),
        'admin' => $staff('admin'),
        'encounter' => $encounter,
        'consultation' => $consultation,
        'order' => LabOrder::factory()->create([
            'branch_id' => $branch->id,
            'consultation_id' => $consultation->id,
            'encounter_id' => $encounter->id,
            'patient_id' => $encounter->patient_id,
            'ordered_by' => $doctor->id,
        ]),
    ];
}

/** A numeric test: reference 13-17, critical <=7 / >=20 (g/dL). */
function labTest(array $attrs = []): LabTest
{
    return LabTest::factory()->create(['branch_id' => test()->w['branch']->id, ...$attrs]);
}

/** An item of the world's order, already received by the lab. */
function receivedItem(?LabTest $test = null): LabOrderItem
{
    static $seq = 0;
    $w = test()->w;
    $test ??= labTest();
    $seq++;

    return LabOrderItem::factory()->status(LabItemStatus::Received)->create([
        'branch_id' => $w['branch']->id,
        'lab_order_id' => $w['order']->id,
        'lab_test_id' => $test->id,
        'accession_no' => sprintf('LBR1-261217-%04d', $seq),
        'received_at' => now(),
    ]);
}

/** Make a user the authenticated one (for audit attribution and branch scope) and return them. */
function as_user(User $user): User
{
    Auth::setUser($user);

    return $user;
}
