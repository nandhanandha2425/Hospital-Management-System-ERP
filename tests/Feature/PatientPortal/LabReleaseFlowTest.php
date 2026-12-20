<?php

use App\Enums\LabItemStatus;
use App\Enums\LabResultStatus;
use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\LabTest;
use App\Models\PatientAccountLink;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\PatientPortal\PortalFixtures;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

uses(PortalFixtures::class);

/*
| One lab result's whole path, over HTTP, with synthetic data:
| lab enters it -> senior technician approves it -> the doctor sees it -> the
| patient portal still hides it -> the treating doctor releases it -> the right
| patient can view and download it -> another patient cannot.
*/

beforeEach(function () {
    $this->setUpPortal();

    $this->meera = $this->signUp('9876500151', 'Meera Pillai', '1992-03-15');
    $this->signOutPatient();
    $this->travel(2)->minutes();
    $this->deepak = $this->signUp('9876500152', 'Deepak Rao', '1979-09-21', 'male');
    $this->signOutPatient();

    $this->tech = F::user('lab_technician');
    $this->senior = User::factory()->withRoles('lab_technician', 'senior_lab_technician')->inBranch($this->branch)->create();

    // Meera's visit with Dr. Kavya Iyer, who ordered a haemoglobin test; the lab has the sample.
    $patientId = (int) PatientAccountLink::acrossBranches()->where('patient_account_id', $this->meera->id)->value('patient_id');
    $this->encounter = Encounter::factory()->create(['branch_id' => $this->branch->id, 'patient_id' => $patientId, 'doctor_id' => $this->doctor->id]);
    $consultation = Consultation::factory()->create(['branch_id' => $this->branch->id, 'encounter_id' => $this->encounter->id, 'doctor_id' => $this->doctor->id]);
    $this->order = LabOrder::factory()->create([
        'branch_id' => $this->branch->id, 'encounter_id' => $this->encounter->id, 'patient_id' => $patientId,
        'consultation_id' => $consultation->id, 'ordered_by' => $this->doctor->id,
    ]);
    $test = LabTest::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Haemoglobin (synthetic)']); // critical at or below 7
    $this->item = LabOrderItem::factory()->status(LabItemStatus::Received)->create([
        'branch_id' => $this->branch->id, 'lab_order_id' => $this->order->id, 'lab_test_id' => $test->id,
        'test_name' => 'Haemoglobin (synthetic)', 'accession_no' => 'LBR1-261215-0001', 'received_at' => now(),
    ]);
});

function asStaff(User $user): void
{
    Auth::guard('patient')->logout();
    test()->actingAs($user);
}

it('shows a critical result to its patient only after the treating doctor releases it', function () {
    $report = "/patient/records/lab-reports/{$this->order->id}";

    // 1. The lab technician enters a critical value.
    asStaff($this->tech);
    $this->post(route('lab.results.store', $this->item), ['value' => '6.1'])->assertRedirect();
    $result = LabResult::query()->where('lab_order_item_id', $this->item->id)->sole();

    // 2. A senior technician approves it.
    asStaff($this->senior);
    $this->post(route('lab.results.approve', $result))->assertRedirect();
    expect($result->fresh()->status)->toBe(LabResultStatus::Approved)->and($result->fresh()->released_at)->toBeNull();

    // 3. The treating doctor sees it, not yet released, with the Release button.
    asStaff($this->doctor);
    $this->getJson(route('lab.results.for-encounter', $this->encounter))->assertOk()
        ->assertJsonPath('results.0.result.value', '6.1')
        ->assertJsonPath('results.0.result.critical', true)
        ->assertJsonPath('results.0.released', false)
        ->assertJsonPath('results.0.can_release', true);
    $this->get(route('lab.results.mine'))->assertInertia(fn (Assert $page) => $page
        ->has('to_release', 1)
        ->where('to_release.0.patient.full_name', 'Meera Pillai')
        ->where('to_release.0.result.value', '6.1'));

    // 4. The portal still hides it: no list entry, no report, no download, though it is critical.
    $this->signInAs($this->meera);
    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page->where('lab_reports', []));
    $this->get('/patient')->assertOk()->assertDontSee('6.1');
    $this->get($report)->assertNotFound()->assertDontSee('6.1');

    // 5. The treating doctor releases it.
    asStaff($this->doctor);
    $this->from(route('lab.results.mine'))->post(route('lab.results.release', $result))->assertRedirect(route('lab.results.mine'));
    expect($result->fresh()->released_by)->toBe($this->doctor->id)
        ->and($result->fresh()->released_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'lab.result.released')->where('user_id', $this->doctor->id)->count())->toBe(1);

    // 6. Meera can now see it and download it.
    $this->signInAs($this->meera);
    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page
        ->has('lab_reports', 1)
        ->where('lab_reports.0.id', (string) $this->order->id)
        ->where('lab_reports.0.tests', ['Haemoglobin (synthetic)'])
        ->where('lab_reports.0.pending', 0));
    $this->get($report)->assertOk()
        ->assertSee('Meera Pillai')
        ->assertSee('6.1')
        ->assertSee('Critically low')
        ->assertSee('Released to you by Dr. Kavya Iyer');
    expect(AuditLog::query()->where('action', 'patient_portal.document_opened')->count())->toBe(1);

    // 7. Deepak, another patient, cannot see it in his list or open it by its link.
    $this->signInAs($this->deepak);
    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page->where('lab_reports', []));
    $this->get($report)->assertNotFound()->assertDontSee('6.1')->assertDontSee('Meera');
    expect(AuditLog::query()->where('action', 'patient_portal.document_opened')->count())->toBe(1);

    // Nor through the staff screens: a patient session is not a staff sign-in.
    $this->getJson(route('lab.results.for-encounter', $this->encounter))->assertUnauthorized();
    $this->get(route('lab.results.show', $this->item))->assertRedirect(route('login'));
    $this->get(route('lab.results.mine'))->assertRedirect(route('login'));
});

it('hides a released result again once the lab corrects it, until the doctor releases the correction', function () {
    $report = "/patient/records/lab-reports/{$this->order->id}";

    asStaff($this->tech);
    $this->post(route('lab.results.store', $this->item), ['value' => '12.4']);
    $v1 = LabResult::query()->where('lab_order_item_id', $this->item->id)->sole();
    asStaff($this->senior);
    $this->post(route('lab.results.approve', $v1));
    asStaff($this->doctor);
    $this->post(route('lab.results.release', $v1))->assertSessionHasNoErrors();

    $this->signInAs($this->meera);
    $this->get($report)->assertOk()->assertSee('12.4');

    // The lab corrects it and another senior technician approves the correction.
    asStaff($this->tech);
    $this->post(route('lab.results.amend', $this->item), ['value' => '10.9', 'amend_reason' => 'Sample re-run after clot'])->assertRedirect();
    $v2 = LabResult::query()->where('lab_order_item_id', $this->item->id)->where('version', 2)->sole();
    asStaff($this->senior);
    $this->post(route('lab.results.approve', $v2))->assertRedirect();

    $this->signInAs($this->meera);
    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page->where('lab_reports', []));
    $this->get($report)->assertNotFound()->assertDontSee('12.4')->assertDontSee('10.9');

    asStaff($this->doctor);
    $this->post(route('lab.results.release', $v2))->assertSessionHasNoErrors();

    $this->signInAs($this->meera);
    $this->get($report)->assertOk()->assertSee('10.9')->assertDontSee('12.4');
});
