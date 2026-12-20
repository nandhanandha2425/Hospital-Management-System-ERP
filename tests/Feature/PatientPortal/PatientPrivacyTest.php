<?php

use App\Enums\ConsultationStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LabFlag;
use App\Enums\LabItemStatus;
use App\Enums\LabResultStatus;
use App\Enums\PrescriptionStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\PatientAccount;
use App\Models\PatientAccountLink;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\PatientPortal\PortalFixtures;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

uses(PortalFixtures::class);

/**
 * Builds Bina's released records and some unreleased ones.
 *
 * @return array<string, int> ids
 */
function binaRecords(int $patientId): array
{
    $branch = test()->branch->id;
    $encounter = Encounter::factory()->create(['branch_id' => $branch, 'patient_id' => $patientId, 'doctor_id' => test()->doctor->id]);
    $consultation = Consultation::factory()->create([
        'branch_id' => $branch, 'encounter_id' => $encounter->id, 'doctor_id' => test()->doctor->id,
        'notes' => 'INTERNAL-NOTE-SYNTHETIC', 'diagnosis' => 'INTERNAL-DIAGNOSIS-SYNTHETIC', 'status' => ConsultationStatus::Signed,
    ]);
    $rx = ['branch_id' => $branch, 'consultation_id' => $consultation->id, 'encounter_id' => $encounter->id, 'patient_id' => $patientId, 'doctor_id' => test()->doctor->id];

    $signed = Prescription::factory()->create($rx);
    PrescriptionItem::factory()->create(['branch_id' => $branch, 'prescription_id' => $signed->id, 'medicine_name' => 'Synthetic Paracetamol']);
    $unsigned = Prescription::factory()->unsigned()->create($rx);
    $cancelled = Prescription::factory()->create([...$rx, 'status' => PrescriptionStatus::Cancelled]);

    $lab = ['branch_id' => $branch, 'consultation_id' => $consultation->id, 'encounter_id' => $encounter->id, 'patient_id' => $patientId, 'ordered_by' => test()->doctor->id];
    $order = LabOrder::factory()->create([...$lab, 'clinical_note' => 'INTERNAL-LAB-NOTE']);
    $ready = LabOrderItem::factory()->status(LabItemStatus::Approved)->create(['branch_id' => $branch, 'lab_order_id' => $order->id, 'accession_no' => 'ACC-1']);
    LabResult::factory()->released()->create(['branch_id' => $branch, 'lab_order_item_id' => $ready->id, 'value' => '13.9', 'comment' => 'INTERNAL-RESULT-COMMENT']);
    $waiting = LabOrderItem::factory()->status(LabItemStatus::Entered)->create(['branch_id' => $branch, 'lab_order_id' => $order->id, 'accession_no' => 'ACC-2']);
    LabResult::factory()->create(['branch_id' => $branch, 'lab_order_item_id' => $waiting->id, 'value' => 'UNAPPROVED-VALUE', 'status' => LabResultStatus::Entered]);
    // Approved by the lab (critical, even) but not released by the doctor: still hidden.
    $unreleased = LabOrderItem::factory()->status(LabItemStatus::Approved)->create(['branch_id' => $branch, 'lab_order_id' => $order->id, 'accession_no' => 'ACC-4']);
    LabResult::factory()->approved()->create(['branch_id' => $branch, 'lab_order_item_id' => $unreleased->id, 'value' => 'UNRELEASED-VALUE', 'flag' => LabFlag::CriticalLow]);

    $draftOnlyOrder = LabOrder::factory()->create($lab);
    $draftItem = LabOrderItem::factory()->status(LabItemStatus::Entered)->create(['branch_id' => $branch, 'lab_order_id' => $draftOnlyOrder->id, 'accession_no' => 'ACC-3']);
    LabResult::factory()->create(['branch_id' => $branch, 'lab_order_item_id' => $draftItem->id, 'status' => LabResultStatus::Entered]);

    $approvedOnlyOrder = LabOrder::factory()->create($lab);
    $approvedOnlyItem = LabOrderItem::factory()->status(LabItemStatus::Approved)->create(['branch_id' => $branch, 'lab_order_id' => $approvedOnlyOrder->id, 'accession_no' => 'ACC-5']);
    LabResult::factory()->approved()->create(['branch_id' => $branch, 'lab_order_item_id' => $approvedOnlyItem->id, 'value' => 'UNRELEASED-VALUE', 'flag' => LabFlag::CriticalHigh]);

    $issued = Invoice::factory()->create([
        'branch_id' => $branch, 'patient_id' => $patientId, 'encounter_id' => $encounter->id, 'invoice_no' => 'INV/2026/000777',
        'status' => InvoiceStatus::Issued, 'issued_at' => now(), 'subtotal_paise' => 50000, 'total_paise' => 50000,
    ]);
    InvoiceItem::factory()->create(['branch_id' => $branch, 'invoice_id' => $issued->id, 'description' => 'Consultation', 'unit_price_paise' => 50000, 'amount_paise' => 50000]);
    $payment = Payment::factory()->create(['branch_id' => $branch, 'invoice_id' => $issued->id, 'amount_paise' => 20000, 'receipt_no' => 'RCT-000777']);
    $draft = Invoice::factory()->create(['branch_id' => $branch, 'patient_id' => $patientId, 'status' => InvoiceStatus::Draft, 'total_paise' => 99900]);

    return [
        'signed' => $signed->id, 'unsigned' => $unsigned->id, 'cancelled' => $cancelled->id,
        'order' => $order->id, 'draft_order' => $draftOnlyOrder->id, 'approved_only_order' => $approvedOnlyOrder->id,
        'invoice' => $issued->id, 'payment' => $payment->id, 'draft_invoice' => $draft->id,
    ];
}

beforeEach(function () {
    $this->setUpPortal();
    $this->asha = $this->signUp('9876500142', 'Asha Verma', '1990-05-10');
    $this->signOutPatient();
    $this->travel(2)->minutes();
    $this->bina = $this->signUp('9876500143', 'Bina Shah', '1985-08-21');
    $this->binaPatientId = (int) PatientAccountLink::acrossBranches()->where('patient_account_id', $this->bina->id)->value('patient_id');
    $this->ids = binaRecords($this->binaPatientId);
    $this->appointment = Appointment::factory()->create([
        'branch_id' => $this->branch->id, 'patient_id' => $this->binaPatientId, 'doctor_id' => $this->doctor->id,
        'slot_start' => F::at('09:00'), 'slot_end' => F::at('09:15'),
    ]);
});

it('shows a patient their own released records only', function () {
    $this->signInAs($this->bina);
    $ids = $this->ids;

    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page
        ->has('prescriptions', 1)
        ->where('prescriptions.0.id', (string) $ids['signed'])
        ->has('lab_reports', 1)
        ->where('lab_reports.0.id', (string) $ids['order'])
        ->where('lab_reports.0.pending', 2));
    $this->get('/patient/bills')->assertInertia(fn (Assert $page) => $page
        ->has('invoices', 1)
        ->where('invoices.0.invoice_no', 'INV/2026/000777')
        ->where('invoices.0.balance_paise', 30000)
        ->where('outstanding_paise', 30000)
        ->where('invoices.0.receipts.0.receipt_no', 'RCT-000777'));
    $this->get('/patient/appointments')->assertInertia(fn (Assert $page) => $page->has('upcoming', 1));

    $this->get("/patient/records/prescriptions/{$ids['signed']}")->assertOk()->assertSee('Synthetic Paracetamol')->assertSee('Bina Shah');
    $this->get("/patient/records/lab-reports/{$ids['order']}")->assertOk()->assertSee('13.9')
        ->assertDontSee('UNAPPROVED-VALUE')->assertDontSee('UNRELEASED-VALUE')->assertDontSee('INTERNAL-RESULT-COMMENT')->assertDontSee('INTERNAL-LAB-NOTE');
    $this->get("/patient/bills/invoices/{$ids['invoice']}")->assertOk()->assertSee('INV/2026/000777');
    $this->get("/patient/bills/receipts/{$ids['payment']}")->assertOk()->assertSee('RCT-000777');

    // Unreleased documents are not found, even by their own patient.
    $this->get("/patient/records/prescriptions/{$ids['unsigned']}")->assertNotFound();
    $this->get("/patient/records/prescriptions/{$ids['cancelled']}")->assertNotFound();
    $this->get("/patient/records/lab-reports/{$ids['draft_order']}")->assertNotFound();
    $this->get("/patient/records/lab-reports/{$ids['approved_only_order']}")->assertNotFound();
    $this->get("/patient/bills/invoices/{$ids['draft_invoice']}")->assertNotFound();

    expect(AuditLog::query()->where('action', 'patient_portal.document_opened')->count())->toBe(4)
        ->and(AuditLog::query()->where('action', 'patient_portal.document_opened')->whereNotNull('user_id')->count())->toBe(0);
});

it('opens every document at the phone\'s width, with each value labelled for small screens', function () {
    $this->signInAs($this->bina);
    $ids = $this->ids;
    $viewport = '<meta name="viewport" content="width=device-width, initial-scale=1">';
    // On narrow screens the tables become labelled lines; printing keeps the tables.
    $phoneOnly = '@media screen and (max-width:32rem)';

    $this->get("/patient/records/prescriptions/{$ids['signed']}")->assertOk()
        ->assertSee($viewport, false)->assertSee($phoneOnly, false)
        ->assertSee('<td data-label="Dose">', false)->assertSee('<td data-label="Frequency">', false)
        ->assertSee('<td data-label="Instructions">', false);
    $this->get("/patient/records/lab-reports/{$ids['order']}")->assertOk()
        ->assertSee($viewport, false)->assertSee($phoneOnly, false)
        ->assertSee('<td data-label="Result">13.9</td>', false);
    $this->get("/patient/bills/invoices/{$ids['invoice']}")->assertOk()
        ->assertSee($viewport, false)->assertSee($phoneOnly, false)
        ->assertSee('<td class="n">1</td><td class="desc">Consultation</td><td class="r" data-label="Qty">1</td>', false)
        ->assertSee('<td data-label="Receipt">RCT-000777</td>', false);
    $this->get("/patient/bills/receipts/{$ids['payment']}")->assertOk()
        ->assertSee($viewport, false);
});

it('never shows consultation notes, diagnoses or internal comments on any patient page', function () {
    $this->signInAs($this->bina);

    foreach (['/patient', '/patient/appointments', '/patient/records', '/patient/bills', '/patient/profile', "/patient/appointments/{$this->appointment->id}"] as $url) {
        $this->get($url)->assertOk()
            ->assertDontSee('INTERNAL-NOTE-SYNTHETIC')
            ->assertDontSee('INTERNAL-DIAGNOSIS-SYNTHETIC')
            ->assertDontSee('INTERNAL-RESULT-COMMENT')
            ->assertDontSee('UNAPPROVED-VALUE')
            ->assertDontSee('UNRELEASED-VALUE');
    }
});

it('keeps two patients apart: no lists, pages or downloads of the other', function () {
    $this->signInAs($this->asha);
    $ids = $this->ids;

    $this->get('/patient/records')->assertInertia(fn (Assert $page) => $page->where('prescriptions', [])->where('lab_reports', []));
    $this->get('/patient/bills')->assertInertia(fn (Assert $page) => $page->where('invoices', [])->where('outstanding_paise', 0));
    $this->get('/patient/appointments')->assertInertia(fn (Assert $page) => $page->where('upcoming', [])->where('past', []));
    $this->get('/patient')->assertInertia(fn (Assert $page) => $page->where('next_appointment', null));

    foreach ([
        "/patient/appointments/{$this->appointment->id}",
        "/patient/records/prescriptions/{$ids['signed']}",
        "/patient/records/lab-reports/{$ids['order']}",
        "/patient/bills/invoices/{$ids['invoice']}",
        "/patient/bills/receipts/{$ids['payment']}",
    ] as $url) {
        $this->get($url)->assertNotFound()->assertDontSee('Bina')->assertInertia(fn (Assert $page) => $page
            ->component('ErrorPage')->where('audience', 'patient'));
    }

    expect(AuditLog::query()->where('action', 'patient_portal.document_opened')->count())->toBe(0);
});

it('stops a pending or rejected link from showing the record it points at', function () {
    PatientAccountLink::acrossBranches()->where('patient_account_id', $this->bina->id)->update(['status' => 'pending']);
    $this->signInAs($this->bina);

    $this->get("/patient/records/prescriptions/{$this->ids['signed']}")->assertNotFound();
    $this->get('/patient/bills')->assertInertia(fn (Assert $page) => $page->where('invoices', []));
});

it('keeps patient and staff sessions apart', function () {
    // A patient session cannot open staff pages.
    $this->signInAs($this->bina);
    $this->get('/patients/search')->assertRedirect('/login');
    $this->get('/appointments')->assertRedirect('/login');
    $this->getJson('/appointments')->assertUnauthorized();

    // Staff signing in ends the patient session in that browser.
    $this->post('/login', ['email' => $this->reception->email, 'password' => 'password']);
    expect(Auth::guard('web')->id())->toBe($this->reception->id)
        ->and(Auth::guard('patient')->check())->toBeFalse();

    // A staff session is not a patient session.
    $this->get('/patient')->assertRedirect('/patient/sign-in');
    $this->get("/patient/records/prescriptions/{$this->ids['signed']}")->assertRedirect('/patient/sign-in');
});

it('keeps signed-in pages out of browser storage and clears them from history when the person changes', function () {
    $this->signInAs($this->bina);
    $ids = $this->ids;

    foreach (['/patient', '/patient/records', "/patient/records/prescriptions/{$ids['signed']}", "/patient/bills/invoices/{$ids['invoice']}"] as $url) {
        expect($this->get($url)->assertOk()->headers->get('Cache-Control'))->toContain('no-store');
    }
    expect($this->get('/patient')->viewData('page'))
        ->encryptHistory->toBeTrue()
        ->clearHistory->toBeFalse();

    // Signing out clears the history, so Back on a shared phone cannot bring the pages back.
    $this->signOutPatient();
    expect($this->get('/patient/sign-in')->viewData('page')['clearHistory'])->toBeTrue();

    // So does the next person signing in on the same phone...
    $this->verifyMobile('9876500142');
    expect($this->get('/patient')->viewData('page')['clearHistory'])->toBeTrue()
        ->and(Auth::guard('patient')->id())->toBe($this->asha->id);

    // ...and staff signing in on it.
    $this->post('/login', ['email' => $this->reception->email, 'password' => 'password']);
    expect(Auth::guard('patient')->check())->toBeFalse()
        ->and($this->get('/dashboards/reception')->assertOk()->viewData('page')['clearHistory'])->toBeTrue();
});

it('records patient sign-ins without ever attributing them to a staff user', function () {
    $logins = AuditLog::query()->where('action', 'patient_portal.signed_in')->get();

    expect($logins)->toHaveCount(2)
        ->and($logins->pluck('user_id')->filter()->all())->toBe([])
        ->and($logins->pluck('metadata.patient_account_id')->all())->toBe([$this->asha->id, $this->bina->id])
        ->and(AuditLog::query()->where('action', 'auth.login')->count())->toBe(0);
});

it('suspends an account immediately', function () {
    $this->signInAs($this->bina);
    PatientAccount::query()->whereKey($this->bina->id)->update(['status' => PatientAccount::STATUS_SUSPENDED]);
    Auth::guard('patient')->setUser(PatientAccount::query()->findOrFail($this->bina->id));

    $this->get('/patient')->assertRedirect('/patient/sign-in');
    expect(Auth::guard('patient')->check())->toBeFalse();
});
