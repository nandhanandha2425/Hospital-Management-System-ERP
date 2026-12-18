<?php

use App\Enums\PrescriptionStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\User;
use App\Services\Consultations\ConsultationService;
use App\Services\Pharmacy\DispensingService;

function rxDoctorWorld(): array
{
    $branch = Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main Branch', 'is_active' => true]);
    $doctor = User::factory()->withRoles('doctor')->inBranch($branch)->create();
    $encounter = Encounter::factory()->inConsult()->create(['branch_id' => $branch->id, 'doctor_id' => $doctor->id]);
    $consultation = Consultation::factory()->create(['branch_id' => $branch->id, 'doctor_id' => $doctor->id, 'encounter_id' => $encounter->id]);

    return [$doctor, $consultation, $consultation->encounter];
}

function rxPayload(array $over = []): array
{
    return ['items' => [['medicine_name' => 'Paracetamol', 'dose' => '1 tablet', 'frequency' => '1-0-1', 'duration_days' => 3, 'route' => 'oral', ...$over]]];
}

it('lets the doctor sign a prescription while the consultation note is still a draft', function () {
    [$doctor, $consultation, $encounter] = rxDoctorWorld();
    $this->actingAs($doctor);
    $id = $this->postJson(route('prescriptions.store', $encounter), rxPayload())->assertCreated()->json('id');

    expect(Prescription::find($id)->isSigned())->toBeFalse();
    $this->postJson(route('prescriptions.sign', $id))->assertOk()->assertJsonPath('signed_by', $doctor->id);

    expect(Prescription::find($id)->isSigned())->toBeTrue()->and($consultation->fresh()->isSigned())->toBeFalse()
        ->and(AuditLog::where('action', 'prescription.signed')->count())->toBe(1);
});

it('signing twice changes nothing and writes one audit row', function () {
    [$doctor, , $encounter] = rxDoctorWorld();
    $this->actingAs($doctor);
    $id = $this->postJson(route('prescriptions.store', $encounter), rxPayload())->json('id');

    $this->postJson(route('prescriptions.sign', $id))->assertOk();
    $first = Prescription::find($id)->signed_at;
    $this->postJson(route('prescriptions.sign', $id))->assertOk();

    expect(Prescription::find($id)->signed_at->equalTo($first))->toBeTrue()
        ->and(AuditLog::where('action', 'prescription.signed')->count())->toBe(1);
});

it('locks the lines once signed: edit refused, cancel with a reason still allowed', function () {
    [$doctor, , $encounter] = rxDoctorWorld();
    $this->actingAs($doctor);
    $id = $this->postJson(route('prescriptions.store', $encounter), rxPayload())->json('id');
    $this->postJson(route('prescriptions.sign', $id))->assertOk();

    $this->putJson(route('prescriptions.update', $id), rxPayload(['dose' => '2 tablets']))->assertUnprocessable()->assertJsonValidationErrors('prescription');
    expect(Prescription::find($id)->items->first()->dose)->toBe('1 tablet');

    $this->postJson(route('prescriptions.cancel', $id), ['reason' => 'Wrong medicine'])->assertOk();
    expect(Prescription::find($id)->status)->toBe(PrescriptionStatus::Cancelled);
    $this->postJson(route('prescriptions.sign', $id))->assertUnprocessable(); // a cancelled prescription cannot be signed
});

it('only the encounter\'s own doctor can sign, and nobody else', function () {
    [$doctor, , $encounter] = rxDoctorWorld();
    $this->actingAs($doctor);
    $id = $this->postJson(route('prescriptions.store', $encounter), rxPayload())->json('id');
    $branch = Branch::query()->where('code', 'BR1')->first();

    foreach (['doctor', 'nurse', 'receptionist', 'pharmacist', 'billing', 'lab_technician', 'admin'] as $role) {
        $other = User::factory()->withRoles($role)->inBranch($branch)->create();
        $this->actingAs($other)->postJson(route('prescriptions.sign', $id))->assertForbidden();
    }
    expect(Prescription::find($id)->isSigned())->toBeFalse();
});

it('signing the consultation note signs the doctor\'s remaining draft prescriptions', function () {
    [$doctor, $consultation, $encounter] = rxDoctorWorld();
    $this->actingAs($doctor);
    $id = $this->postJson(route('prescriptions.store', $encounter), rxPayload())->json('id');
    $cancelled = Prescription::factory()->unsigned()->create(['consultation_id' => $consultation->id, 'encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'doctor_id' => $doctor->id, 'branch_id' => $encounter->branch_id, 'status' => PrescriptionStatus::Cancelled]);

    app(ConsultationService::class)->sign($consultation, $doctor, ['diagnosis' => 'Synthetic diagnosis']);

    expect(Prescription::find($id)->isSigned())->toBeTrue()->and($cancelled->fresh()->isSigned())->toBeFalse();
});

it('a repeated click on Save does not create a second identical prescription', function () {
    [$doctor, , $encounter] = rxDoctorWorld();
    $this->actingAs($doctor);
    $first = $this->postJson(route('prescriptions.store', $encounter), rxPayload())->json('id');
    $second = $this->postJson(route('prescriptions.store', $encounter), rxPayload())->json('id');

    expect($second)->toBe($first)->and(Prescription::where('encounter_id', $encounter->id)->count())->toBe(1);

    $this->postJson(route('prescriptions.store', $encounter), rxPayload(['dose' => '2 tablets']))->assertCreated();
    expect(Prescription::where('encounter_id', $encounter->id)->count())->toBe(2);
});

it('the pharmacist can dispense only after the doctor has signed', function () {
    [$doctor, , $encounter] = rxDoctorWorld();
    $this->actingAs($doctor);
    $id = $this->postJson(route('prescriptions.store', $encounter), rxPayload())->json('id');
    $rx = Prescription::find($id);
    $pharmacist = User::factory()->withRoles('pharmacist')->inBranch(Branch::query()->where('code', 'BR1')->first())->create();
    Medicine::factory()->create();

    expect(app(DispensingService::class)->blockedReason($rx))->toContain('not signed');
    $this->actingAs($doctor)->postJson(route('prescriptions.sign', $id))->assertOk();
    expect(app(DispensingService::class)->blockedReason($rx->fresh()))->toBeNull();
    $this->actingAs($pharmacist)->get('/pharmacy/queue')->assertOk();
});
