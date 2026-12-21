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
use App\Services\Scheduling\SlotGenerator;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\PatientPortal\PortalFixtures;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

uses(PortalFixtures::class);

/*
| One lab result's whole path, over HTTP, with synthetic data:
| lab enters it -> senior technician approves it -> the doctor sees it -> the
| patient portal still hides it -> the treating doctor releases it -> the right
| patient can view and download it -> another patient cannot.
| Then a released report through a lab correction: the patient sees "Being
| updated" with no values and no printing until the doctor releases the
| correction, which shows as a corrected result.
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

/** Enter a value for the test, have another technician approve it and the treating doctor release it. */
function labFlowRelease(string $value): LabResult
{
    $t = test();
    asStaff($t->tech);
    $t->post(route('lab.results.store', $t->item), ['value' => $value])->assertRedirect();
    $result = LabResult::query()->where('lab_order_item_id', $t->item->id)->sole();
    asStaff($t->senior);
    $t->post(route('lab.results.approve', $result))->assertRedirect();
    asStaff($t->doctor);
    $t->post(route('lab.results.release', $result))->assertSessionHasNoErrors();

    return $result->fresh();
}

/** The lab starts correcting the released result: a new version waiting for approval. */
function labFlowCorrect(string $value, string $reason): LabResult
{
    $t = test();
    asStaff($t->tech);
    $t->post(route('lab.results.amend', $t->item), ['value' => $value, 'amend_reason' => $reason])->assertRedirect();

    return LabResult::query()->where('lab_order_item_id', $t->item->id)->orderByDesc('version')->firstOrFail();
}

/**
 * Meera's Records page lists this one lab order as given.
 *
 * @param  list<string>  $tests
 * @param  list<string>  $corrected
 * @param  list<string>  $updating
 */
function labFlowRecordsRow(array $tests, array $corrected, array $updating, bool $printable): void
{
    $t = test();
    $t->get('/patient/records')->assertInertia(fn (Assert $page) => $page
        ->has('lab_reports', 1)
        ->where('lab_reports.0.id', (string) $t->order->id)
        ->where('lab_reports.0.tests', $tests)
        ->where('lab_reports.0.corrected', $corrected)
        ->where('lab_reports.0.updating', $updating)
        ->where('lab_reports.0.printable', $printable)
        ->where('lab_reports.0.pending', 0));
}

/**
 * The report opens at the phone's own width (not zoomed out), with a working Print button,
 * and its print view is the full report.
 */
function labFlowAssertPrintable(TestResponse $response): TestResponse
{
    return $response->assertOk()
        ->assertSee('<meta name="viewport" content="width=device-width, initial-scale=1">', false)
        ->assertSee('<body class="">', false)
        ->assertSee('<button type="button" onclick="window.print()">Print</button>', false)
        ->assertDontSee('Printing is turned off');
}

/**
 * The report shows the test as being updated, without the values given: Print is turned off,
 * and the print view holds only a notice.
 *
 * @param  list<string>  $hidden
 */
function labFlowAssertBeingUpdated(TestResponse $response, array $hidden): TestResponse
{
    $response->assertOk()
        ->assertSeeText('Haemoglobin (synthetic)')
        ->assertSeeText('Being updated. Your doctor will share the new result.')
        ->assertSee('<meta name="viewport" content="width=device-width, initial-scale=1">', false)
        ->assertSee('<body class="no-print">', false)
        ->assertSee('<button type="button" disabled aria-describedby="print-note">Print</button>', false)
        ->assertDontSee('window.print()', false)
        ->assertSeeText('Printing is turned off until your doctor shares the new result.')
        ->assertSeeText('This report is being updated. Your doctor will share the new result. You can print the report after that.')
        ->assertDontSee('Corrected result');
    foreach ($hidden as $text) {
        $response->assertDontSee($text);
    }

    return $response;
}

/** A time as the patient's report shows it. */
function labFlowTime(CarbonInterface $time): string
{
    return $time->setTimezone(SlotGenerator::timezone())->format('d M Y, g:i A');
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

it('lets the patient follow a released report through a lab correction', function () {
    $report = "/patient/records/lab-reports/{$this->order->id}";
    $reason = 'Sample re-run after clot';
    $opened = fn () => AuditLog::query()->where('action', 'patient_portal.document_opened')->count();

    // The original: entered, approved by a second technician, released by the treating doctor.
    $v1 = labFlowRelease('12.4');

    // 1. Meera sees the released original in Records and by its link, and can print it.
    $this->signInAs($this->meera);
    labFlowRecordsRow(tests: ['Haemoglobin (synthetic)'], corrected: [], updating: [], printable: true);
    labFlowAssertPrintable($this->get($report))->assertSee('12.4')->assertSee('Released to you by Dr. Kavya Iyer')
        ->assertDontSee('Corrected result')->assertDontSee('Being updated');

    // 2. Hours later the lab starts a correction. While it waits for approval the test stays
    //    listed as being updated: neither value, not the lab's reason, and no printing.
    $this->travel(3)->hours();
    $v2 = labFlowCorrect('10.9', $reason);
    expect($v2->status)->toBe(LabResultStatus::Entered)
        ->and($v1->fresh()->status)->toBe(LabResultStatus::Approved);

    $this->signInAs($this->meera);
    labFlowRecordsRow(tests: [], corrected: [], updating: ['Haemoglobin (synthetic)'], printable: false);
    labFlowAssertBeingUpdated($this->get($report), ['12.4', '10.9', $reason]);

    // Deepak, an unrelated patient, gets "not found": no status, no test name.
    $this->signInAs($this->deepak);
    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page->where('lab_reports', []));
    $this->get($report)->assertNotFound()->assertDontSee('Being updated')->assertDontSee('Haemoglobin')->assertDontSee('Meera');

    // An unapproved correction cannot be released.
    asStaff($this->doctor);
    $this->postJson(route('lab.results.release', $v2))->assertStatus(409);

    // 3. A senior technician approves the correction. Until the doctor releases it, the
    //    patient still sees only that the test is being updated.
    asStaff($this->senior);
    $this->post(route('lab.results.approve', $v2))->assertRedirect();
    expect($v1->fresh()->status)->toBe(LabResultStatus::Superseded)
        ->and($v2->fresh()->status)->toBe(LabResultStatus::Approved)
        ->and($v2->fresh()->released_at)->toBeNull();

    $this->signInAs($this->meera);
    labFlowRecordsRow(tests: [], corrected: [], updating: ['Haemoglobin (synthetic)'], printable: false);
    labFlowAssertBeingUpdated($this->get($report), ['12.4', '10.9', $reason]);

    asStaff($this->doctor);
    $this->getJson(route('lab.results.for-encounter', $this->encounter))->assertOk()
        ->assertJsonPath('results.0.result.value', '10.9')
        ->assertJsonPath('results.0.released', false)
        ->assertJsonPath('results.0.can_release', true);

    // 4. The treating doctor releases the correction. Meera sees the new value marked as a
    //    corrected result, with when the earlier result was released, and can print again.
    $this->travel(20)->minutes();
    $this->post(route('lab.results.release', $v2))->assertSessionHasNoErrors();
    $previous = labFlowTime($v1->fresh()->released_at);

    $this->signInAs($this->meera);
    labFlowRecordsRow(tests: ['Haemoglobin (synthetic)'], corrected: ['Haemoglobin (synthetic)'], updating: [], printable: true);
    labFlowAssertPrintable($this->get($report))->assertSee('10.9')
        // Labelled, so the value still reads clearly when a phone stacks the table.
        ->assertSee('<td data-label="Result">10.9<br><span class="status">Corrected result</span></td>', false)
        ->assertSeeText("Corrected result. It replaces the result released to you on {$previous}.")
        ->assertSeeText('Released to you by Dr. Kavya Iyer, '.labFlowTime($v2->fresh()->released_at).'.')
        ->assertDontSee('12.4')->assertDontSee($reason)->assertDontSee('Being updated');

    // Deepak still gets "not found".
    $this->signInAs($this->deepak);
    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page->where('lab_reports', []));
    $this->get($report)->assertNotFound()->assertDontSee('10.9')->assertDontSee('12.4')->assertDontSee('Corrected result')->assertDontSee('Meera');

    // Meera's four openings are audited; Deepak's attempts are not openings.
    expect($opened())->toBe(4)
        ->and(AuditLog::query()->where('action', 'lab.result.released')->count())->toBe(2);
});

it('shows the released result again when the approver sends the correction back', function () {
    $report = "/patient/records/lab-reports/{$this->order->id}";
    labFlowRelease('12.4');
    $v2 = labFlowCorrect('10.9', 'Possible transcription error');

    $this->signInAs($this->meera);
    labFlowAssertBeingUpdated($this->get($report), ['12.4', '10.9']);

    // The approver sends the correction back: the released original is the current result again.
    asStaff($this->senior);
    $this->post(route('lab.results.return', $v2), ['reason' => 'Original value confirmed on re-run'])->assertRedirect();
    expect($v2->fresh()->status)->toBe(LabResultStatus::Returned)
        ->and($this->item->fresh()->status)->toBe(LabItemStatus::Approved);

    $this->signInAs($this->meera);
    labFlowRecordsRow(tests: ['Haemoglobin (synthetic)'], corrected: [], updating: [], printable: true);
    labFlowAssertPrintable($this->get($report))->assertSee('12.4')
        ->assertDontSee('10.9')->assertDontSee('Corrected result')->assertDontSee('Original value confirmed');
});

it('names the latest earlier release when a result is corrected twice', function () {
    $report = "/patient/records/lab-reports/{$this->order->id}";
    $v1 = labFlowRelease('12.4');

    foreach (['10.9' => 'Sample re-run after clot', '11.2' => 'Analyser recalibrated'] as $value => $reason) {
        $this->travel(2)->hours();
        $correction = labFlowCorrect((string) $value, $reason);
        asStaff($this->senior);
        $this->post(route('lab.results.approve', $correction))->assertRedirect();
        asStaff($this->doctor);
        $this->post(route('lab.results.release', $correction))->assertSessionHasNoErrors();
    }
    $v2 = LabResult::query()->where('lab_order_item_id', $this->item->id)->where('version', 2)->sole();

    $this->signInAs($this->meera);
    labFlowAssertPrintable($this->get($report))->assertSee('11.2')->assertDontSee('10.9')->assertDontSee('12.4')
        ->assertSeeText('Corrected result. It replaces the result released to you on '.labFlowTime($v2->released_at).'.')
        ->assertDontSeeText(labFlowTime($v1->released_at));
});

it('lets a named covering doctor release only the assigned order and exposes it only to its linked patient', function () {
    $admin = F::user('admin');
    $cover = F::doctor();
    $otherDoctor = F::doctor();
    $otherOrder = LabOrder::factory()->create([
        'branch_id' => $this->order->branch_id,
        'encounter_id' => $this->encounter->id,
        'patient_id' => $this->order->patient_id,
        'consultation_id' => $this->order->consultation_id,
        'ordered_by' => $this->doctor->id,
    ]);
    asStaff($this->tech);
    $this->post(route('lab.results.store', $this->item), ['value' => '10.5'])->assertRedirect();

    $result = LabResult::query()->where('lab_order_item_id', $this->item->id)->sole();
    $otherItem = LabOrderItem::factory()->status(LabItemStatus::Received)->create([
        'branch_id' => $this->order->branch_id, 'lab_order_id' => $otherOrder->id,
        'lab_test_id' => $this->item->lab_test_id, 'test_name' => $this->item->test_name,
    ]);
    $this->post(route('lab.results.store', $otherItem), ['value' => '11.5'])->assertRedirect();
    $otherResult = LabResult::query()->where('lab_order_item_id', $otherItem->id)->sole();

    asStaff($this->senior);
    $this->post(route('lab.results.approve', $result))->assertRedirect();
    $this->post(route('lab.results.approve', $otherResult))->assertRedirect();

    asStaff($cover);
    $this->post(route('lab.results.release', $result))->assertForbidden();
    $this->put(route('lab.results.coverage.update', $this->order), ['doctor_id' => $cover->id])->assertForbidden();

    asStaff($admin);
    $coverage = route('lab.results.coverage.index', ['order_id' => $this->order->id]);
    $this->get($coverage)->assertInertia(fn (Assert $page) => $page
        ->component('hms/admin/LabReleaseCoverage')->has('orders', 1)
        ->where('orders.0.id', (string) $this->order->id)
        ->missing('orders.0.results')->missing('orders.0.patient'));
    $this->from($coverage)->put(route('lab.results.coverage.update', $this->order), ['doctor_id' => $cover->id])
        ->assertSessionHasNoErrors()->assertRedirect($coverage);
    $this->post(route('lab.results.release', $result))->assertForbidden();

    asStaff($otherDoctor);
    $this->post(route('lab.results.release', $result), ['released_by' => $cover->id])->assertForbidden();

    asStaff($cover);
    $this->get(route('lab.results.mine'))->assertInertia(fn (Assert $page) => $page
        ->has('to_release', 1)->where('to_release.0.result.id', (string) $result->id)->where('to_release.0.can_release', true));
    $this->post(route('lab.results.release', $otherResult))->assertForbidden();
    $this->post(route('lab.results.release', $result), ['released_by' => $this->doctor->id])->assertSessionHasNoErrors();
    $this->post(route('lab.results.release', $result))->assertSessionHasNoErrors();

    expect($result->fresh()->released_by)->toBe($cover->id)
        ->and($otherResult->fresh()->released_at)->toBeNull()
        ->and($this->item->fresh()->doctor_viewed_at)->toBeNull();
    $assignment = AuditLog::query()->where('action', 'lab.release_coverage.assigned')->sole();
    $released = AuditLog::query()->where('action', 'lab.result.released')->sole();
    expect($assignment->user_id)->toBe($admin->id)
        ->and($assignment->metadata['covering_doctor_id'])->toBe($cover->id)
        ->and($released->user_id)->toBe($cover->id)
        ->and($released->metadata['covering_doctor'])->toBeTrue();
    $this->artisan('audit:verify')->assertSuccessful();

    $this->signInAs($this->meera);
    $this->get('/patient/records/lab-reports/'.$this->order->id)->assertOk()->assertSee('10.5');
    $this->signInAs($this->deepak);
    $this->get('/patient/records/lab-reports/'.$this->order->id)->assertNotFound();
});

it('denies coverage across branches or for ineligible staff and blocks release after revocation or expiry', function () {
    $admin = User::factory()->withRoles('admin', 'doctor')->inBranch($this->branch)->create();
    $outside = F::branch('BR2');
    $outsideDoctor = F::doctor($outside);
    $outsideAdmin = F::user('admin', $outside);
    $inactive = User::factory()->withRoles('doctor')->inBranch($this->branch)->inactive()->create();
    $cover = F::doctor();

    asStaff($this->tech);
    $this->post(route('lab.results.store', $this->item), ['value' => '10.5'])->assertRedirect();
    $result = LabResult::query()->where('lab_order_item_id', $this->item->id)->sole();
    asStaff($this->senior);
    $this->post(route('lab.results.approve', $result))->assertRedirect();

    $update = route('lab.results.coverage.update', $this->order);
    asStaff($outsideAdmin);
    $this->put($update, ['doctor_id' => $outsideDoctor->id])->assertNotFound();
    $this->get(route('lab.results.coverage.index', ['order_id' => $this->order->id]))
        ->assertInertia(fn (Assert $page) => $page->has('orders', 0));
    asStaff($admin);
    foreach ([$outsideDoctor, $inactive, $this->tech, $admin, $this->doctor] as $ineligible) {
        $this->putJson($update, ['doctor_id' => $ineligible->id])->assertUnprocessable()->assertJsonValidationErrors('doctor_id');
    }
    $this->put($update, ['doctor_id' => $cover->id])->assertSessionHasNoErrors();
    $this->delete(route('lab.results.coverage.destroy', $this->order))->assertSessionHasNoErrors();
    expect(AuditLog::query()->where('action', 'lab.release_coverage.revoked')->sole()->metadata['previous_doctor_id'])->toBe($cover->id);

    asStaff($cover);
    $this->post(route('lab.results.release', $result))->assertForbidden();
    asStaff($admin);
    $this->put($update, ['doctor_id' => $cover->id])->assertSessionHasNoErrors();

    $this->travel(24)->hours();
    asStaff($cover);
    $this->get(route('lab.results.mine'))->assertInertia(fn (Assert $page) => $page->has('to_release', 0));
    $this->post(route('lab.results.release', $result))->assertForbidden();
    expect($result->fresh()->released_at)->toBeNull();
    asStaff($this->doctor);
    $this->post(route('lab.results.release', $result))->assertSessionHasNoErrors();
    expect($result->fresh()->released_by)->toBe($this->doctor->id);
});
