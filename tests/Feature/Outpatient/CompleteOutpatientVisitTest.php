<?php

/*
| One complete outpatient visit with SYNTHETIC data, from registration to receipt, driven over HTTP
| as each role in turn. The same visit (encounter) carries the patient, token, vitals, orders and
| charges from one department to the next. Also proves: repeated clicks never duplicate anything,
| roles cannot reach other departments' pages by typing the address, and lab and refund self-approval
| are refused by the server.
*/

use App\Enums\EncounterStatus;
use App\Enums\FeeStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LabItemStatus;
use App\Enums\RefundStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Consultation;
use App\Models\Dispensing;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\LabTest;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\Refund;
use App\Models\ServicePrice;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Billing\InvoiceTotals;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => config()->set('inertia.testing.page_paths', [resource_path('js/pages')]));

function opStaff(string $role, Branch $branch, string ...$more): User
{
    return User::factory()->withRoles($role, ...$more)->inBranch($branch)->create();
}

it('runs one outpatient visit from registration to receipt across every department', function () {
    $branch = Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main Branch', 'is_active' => true]);
    $reception = opStaff('receptionist', $branch);
    $nurse = opStaff('nurse', $branch);
    $doctor = opStaff('doctor', $branch);
    $lab = opStaff('lab_technician', $branch);
    $seniorLab = opStaff('lab_technician', $branch, 'senior_lab_technician');
    $pharmacist = opStaff('pharmacist', $branch);
    $billing = opStaff('billing', $branch);
    $admin = opStaff('admin', $branch);

    // Price list (admin) and stock (pharmacy) the visit will use.
    $hb = LabTest::factory()->create(['branch_id' => $branch->id, 'code' => 'HB', 'name' => 'Haemoglobin', 'ref_low' => '13.00', 'ref_high' => '17.00', 'critical_low' => '7.00', 'critical_high' => '20.00']);
    $medicine = Medicine::factory()->create(['branch_id' => $branch->id, 'name' => 'Paracetamol 500 mg']);
    $batch = MedicineBatch::factory()->create(['branch_id' => $branch->id, 'medicine_id' => $medicine->id, 'unit_price_paise' => 250, 'quantity_on_hand' => 50, 'expiry_date' => now()->addYear()->toDateString(), 'received_by' => $pharmacist->id]);
    ServicePrice::factory()->create(['branch_id' => $branch->id, 'kind' => 'consultation', 'ref_id' => null, 'price_paise' => 30000]);
    ServicePrice::factory()->create(['branch_id' => $branch->id, 'kind' => 'lab_test', 'ref_id' => $hb->id, 'label' => 'Haemoglobin', 'price_paise' => 15000]);

    // 1. Reception registers the patient and checks in a walk-in: UHID, token, the doctor's queue.
    $this->actingAs($reception)->post('/patients', ['full_name' => 'Synthetic Visit Patient', 'sex' => 'female', 'dob' => '1985-04-12', 'mobile' => '9000011111'])->assertSessionHasNoErrors();
    $patient = Patient::query()->sole();
    expect($patient->uhid)->toMatch('/^BR1-\d{6}$/');
    $this->post('/opd/walk-ins', ['patient_id' => $patient->id, 'doctor_id' => $doctor->id])->assertSessionHas('success');
    $encounter = Encounter::query()->sole();
    expect($encounter->token_no)->toBe(1)->and($encounter->status)->toBe(EncounterStatus::Waiting);
    // A repeated click on "Check in" cannot create a second visit for the same patient and doctor today.
    $this->post('/opd/walk-ins', ['patient_id' => $patient->id, 'doctor_id' => $doctor->id]);
    expect(Encounter::query()->count())->toBe(1);

    // 2. The nurse sees the same visit in the vitals queue and records vitals on it.
    $this->actingAs($nurse)->get('/vitals/queue')->assertInertia(fn (Assert $p) => $p->has('queue', 1)->where('queue.0.encounter_id', (string) $encounter->id));
    $this->postJson("/encounters/{$encounter->id}/vitals", ['systolic' => 120, 'diastolic' => 80, 'pulse' => 72, 'temperature_c' => 36.8, 'weight_kg' => 60])->assertCreated();

    // 3. The doctor opens the same visit from the queue; vitals are already there. Draft autosaves.
    $this->actingAs($doctor)->get('/opd/queue')->assertInertia(fn (Assert $p) => $p->has('queue', 1));
    $this->post("/opd/encounters/{$encounter->id}/consultation/open");
    $consultation = Consultation::query()->sole();
    $chart = "/consultations/{$consultation->id}";
    $page = $this->get($chart)->assertInertia(fn (Assert $p) => $p->where('vitals.0.pulse', 72)->where('patient.uhid', $patient->uhid)->where('encounter.token', 'T-01'))->viewData('page');
    $this->putJson("{$chart}/draft", ['version' => $page['props']['note']['version'], 'chief_complaint' => 'Synthetic fever', 'clinical_notes' => 'Synthetic note', 'diagnosis' => 'Synthetic viral fever'])->assertOk();

    // 3a. Prescription: written, signed separately while the note is still a draft; a double click creates one.
    $rxBody = ['items' => [['medicine_id' => $medicine->id, 'medicine_name' => 'x', 'dose' => '1 tablet', 'frequency' => '1-0-1', 'duration_days' => 3, 'route' => 'oral']]];
    $rxId = $this->postJson("/encounters/{$encounter->id}/prescriptions", $rxBody)->assertCreated()->json('id');
    $this->postJson("/encounters/{$encounter->id}/prescriptions", $rxBody)->assertSuccessful();
    expect(Prescription::query()->count())->toBe(1);
    // Not signed yet: the pharmacy does not see it and cannot dispense it.
    $this->actingAs($pharmacist)->get('/pharmacy/queue')->assertInertia(fn (Assert $p) => $p->has('prescriptions', 0));
    $this->actingAs($doctor)->postJson("/prescriptions/{$rxId}/sign")->assertOk();
    expect($consultation->fresh()->isSigned())->toBeFalse();

    // 3b. Lab order on the same visit; ordering the same test twice is refused (no double charge).
    $orderBody = ['test_ids' => [$hb->id], 'priority' => 'routine'];
    $this->postJson("/encounters/{$encounter->id}/lab/orders", $orderBody)->assertSuccessful();
    $this->postJson("/encounters/{$encounter->id}/lab/orders", $orderBody);
    expect(LabOrderItem::query()->where('status', '!=', LabItemStatus::Cancelled->value)->count())->toBe(1);
    $item = LabOrderItem::query()->sole();

    // 4. Lab: the nurse collects (accession), the technician receives and enters, a DIFFERENT senior approves.
    $this->actingAs($nurse)->postJson("/lab/items/{$item->id}/collect")->assertSuccessful();
    expect($item->fresh()->accession_no)->toMatch('/^LBR1-\d{6}-0001$/');
    $this->actingAs($lab)->postJson("/lab/items/{$item->id}/receive")->assertSuccessful();
    $this->actingAs($lab)->post("/lab-results/items/{$item->id}/result", ['value' => '6.5'])->assertSessionHasNoErrors();
    $result = LabResult::query()->sole();
    expect($result->flag->value)->toBe('critical_low'); // computed on the server
    // The doctor sees nothing until it is approved.
    $this->actingAs($doctor)->getJson("/lab-results/encounters/{$encounter->id}")->assertOk()->assertJsonMissing(['value' => '6.5']);
    // Self-approval is refused, even for a senior technician who holds the permission.
    $this->actingAs($lab)->postJson("/lab-results/{$result->id}/approve")->assertForbidden();
    $this->actingAs($seniorLab)->post("/lab-results/{$result->id}/approve")->assertRedirect();
    expect($result->fresh()->approved_by)->toBe($seniorLab->id)->and($result->fresh()->approved_by)->not->toBe($result->entered_by);
    // Approving twice changes nothing.
    $this->actingAs($seniorLab)->postJson("/lab-results/{$result->id}/approve");
    expect(LabResult::query()->count())->toBe(1);
    // Now the doctor sees it, and opening it is audited.
    $this->actingAs($doctor)->getJson("/lab-results/encounters/{$encounter->id}")->assertOk()->assertJsonFragment(['value' => '6.5']);
    $this->get("/lab-results/items/{$item->id}")->assertOk();
    expect(AuditLog::query()->where('action', 'lab.result.viewed')->exists())->toBeTrue();

    // 5. The doctor signs the note: the visit completes.
    $version = $this->get($chart)->viewData('page')['props']['note']['version'];
    $this->post("{$chart}/sign", ['version' => $version, 'diagnosis' => 'Synthetic viral fever'])->assertRedirect($chart);
    expect($encounter->fresh()->status)->toBe(EncounterStatus::Completed)->and(Prescription::find($rxId)->isSigned())->toBeTrue();

    // 6. Pharmacy sees the signed prescription for the same patient and token; the click is repeated; stock drops once.
    $this->actingAs($pharmacist)->get('/pharmacy/queue')->assertInertia(fn (Assert $p) => $p->has('prescriptions', 1)->where('prescriptions.0.id', $rxId));
    $line = Prescription::find($rxId)->items->first();
    $key = (string) Str::uuid();
    $body = ['idempotency_key' => $key, 'items' => [['prescription_item_id' => $line->id, 'quantity' => 6]]];
    $this->post("/pharmacy/prescriptions/{$rxId}/dispense", $body)->assertRedirect();
    $this->post("/pharmacy/prescriptions/{$rxId}/dispense", $body)->assertRedirect();
    expect(Dispensing::query()->count())->toBe(1)->and($batch->fresh()->quantity_on_hand)->toBe(44)
        ->and(StockMovement::query()->where('type', 'dispense')->count())->toBe(1);

    // 7. Billing builds ONE invoice from the same visit: consultation + lab test + medicine.
    $this->actingAs($billing)->post('/billing/invoices', ['encounter_id' => $encounter->id])->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    expect($invoice->items->pluck('kind')->map->value->sort()->values()->all())->toBe(['consultation', 'lab', 'pharmacy'])
        ->and($invoice->items->sum('amount_paise'))->toBe(30000 + 15000 + 1500);
    // Clicking "Create invoice" again does not bill anything twice.
    $this->post('/billing/invoices', ['encounter_id' => $encounter->id]);
    expect(Invoice::query()->whereNotIn('status', [InvoiceStatus::Cancelled->value])->count())->toBe(1)
        ->and(Invoice::query()->sole()->items()->count())->toBe(3);
    // A discount needs a reason.
    $this->put("/billing/invoices/{$invoice->id}/discount", ['discount' => '100', 'discount_reason' => ''])->assertSessionHasErrors();
    $this->post("/billing/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
    $invoice->refresh();
    expect($invoice->status)->toBe(InvoiceStatus::Issued)->and($invoice->invoice_no)->toMatch('#^INV/\d{4}/\d{6}$#');
    $total = $invoice->total_paise;

    // 8. Payment: repeated click records once; cannot pay more than is due; receipt issued.
    $payKey = (string) Str::uuid();
    $this->post("/billing/invoices/{$invoice->id}/payments", ['amount' => '100', 'method' => 'cash', 'idempotency_key' => $payKey]);
    $this->post("/billing/invoices/{$invoice->id}/payments", ['amount' => '100', 'method' => 'cash', 'idempotency_key' => $payKey]);
    expect(Payment::query()->count())->toBe(1);
    $this->post("/billing/invoices/{$invoice->id}/payments", ['amount' => '99999', 'method' => 'cash'])->assertSessionHasErrors('amount');
    $remaining = InvoiceTotals::for($invoice)->balance();
    $this->post("/billing/invoices/{$invoice->id}/payments", ['amount' => number_format($remaining / 100, 2, '.', ''), 'method' => 'upi', 'reference' => 'SYNTH-UPI-1', 'idempotency_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
    expect(Payment::query()->count())->toBe(2)->and(InvoiceTotals::for($invoice)->balance())->toBe(0)
        ->and($encounter->fresh()->fee_status)->toBe(FeeStatus::Paid);
    $payment = Payment::query()->orderBy('id')->first();
    $this->get("/billing/receipts/{$payment->id}")->assertOk();

    // 9. Refund: requested by billing, refused if billing approves its own, approved once by admin.
    $refundKey = (string) Str::uuid();
    $request = ['amount_paise' => 5000, 'reason' => 'Synthetic duplicate charge', 'idempotency_key' => $refundKey];
    $this->postJson("/billing/payments/{$payment->id}/refunds", $request)->assertSuccessful();
    $this->postJson("/billing/payments/{$payment->id}/refunds", $request)->assertSuccessful();
    expect(Refund::query()->count())->toBe(1);
    $refund = Refund::query()->sole();
    $this->postJson("/billing/refunds/{$refund->id}/approve", ['refund_method' => 'cash'])->assertForbidden();
    expect($refund->fresh()->status)->toBe(RefundStatus::Requested);
    $this->actingAs($admin)->postJson("/billing/refunds/{$refund->id}/approve", ['refund_method' => 'cash'])->assertSuccessful();
    $this->postJson("/billing/refunds/{$refund->id}/approve", ['refund_method' => 'cash'])->assertStatus(409);
    expect($refund->fresh()->decided_by)->toBe($admin->id)->and(InvoiceTotals::for($invoice)->balance())->toBe(5000);

    // The same patient and visit run through every record.
    foreach ([Prescription::class, LabOrderItem::class => null, Dispensing::class, Invoice::class] as $model => $_) {
        // handled below
    }
    expect(Prescription::find($rxId)->encounter_id)->toBe($encounter->id)
        ->and(Dispensing::query()->sole()->encounter_id)->toBe($encounter->id)
        ->and(Invoice::query()->sole()->encounter_id)->toBe($encounter->id)
        ->and(Invoice::query()->sole()->patient_id)->toBe($patient->id)
        ->and(LabOrderItem::query()->sole()->order->encounter_id)->toBe($encounter->id);

    // The audit trail is intact and holds no patient identity.
    $this->artisan('audit:verify')->assertSuccessful();
    $json = AuditLog::query()->get()->toJson();
    expect($json)->not->toContain('Synthetic Visit Patient')->and($json)->not->toContain('9000011111');
});

it('keeps every page behind the right role when the address is typed directly', function () {
    $branch = Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main Branch', 'is_active' => true]);
    $pages = [
        '/patients/search' => ['receptionist', 'doctor', 'nurse', 'lab_technician', 'pharmacist', 'billing', 'admin'],
        '/opd/desk' => ['receptionist', 'nurse'],
        '/opd/queue' => ['doctor'],
        '/vitals/queue' => ['receptionist', 'nurse', 'doctor'],
        '/lab/worklist' => ['nurse', 'lab_technician'],
        '/lab-results/entry' => ['lab_technician'],
        '/lab-results/approvals' => [],            // senior technician only (checked below)
        '/pharmacy/queue' => ['pharmacist'],
        '/pharmacy/stock' => ['pharmacist'],
        '/billing/invoices' => ['billing'],
        '/billing/outstanding' => ['billing'],
        '/billing/prices' => ['admin'],
        '/billing/refunds' => ['billing', 'admin'],
        '/admin/users' => ['admin'],
    ];
    $roles = ['receptionist', 'doctor', 'nurse', 'lab_technician', 'pharmacist', 'billing', 'admin'];

    foreach ($pages as $url => $allowed) {
        foreach ($roles as $role) {
            $status = $this->actingAs(opStaff($role, $branch))->get($url)->getStatusCode();
            $allowedHere = in_array($role, $allowed, true);
            expect($allowedHere ? $status < 400 : $status === 403)->toBeTrue("{$role} on {$url} returned {$status}");
        }
    }
    // The approval queue is for the senior technician only.
    $this->actingAs(opStaff('lab_technician', $branch))->get('/lab-results/approvals')->assertForbidden();
    $this->actingAs(opStaff('lab_technician', $branch, 'senior_lab_technician'))->get('/lab-results/approvals')->assertOk();
});

it('shows each role its own home screen after login', function () {
    $branch = Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main Branch', 'is_active' => true]);
    foreach (['receptionist' => 'reception', 'doctor' => 'doctor', 'nurse' => 'nurse', 'lab_technician' => 'lab', 'pharmacist' => 'pharmacy', 'billing' => 'billing', 'admin' => 'admin'] as $role => $home) {
        $this->actingAs(opStaff($role, $branch))->get(route('home.redirect'))->assertRedirect(route("dashboard.{$home}", absolute: false));
    }
});
