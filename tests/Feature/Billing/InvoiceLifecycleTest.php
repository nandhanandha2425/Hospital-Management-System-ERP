<?php

use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\LabItemStatus;
use App\Models\Dispensing;
use App\Models\DispensingItem;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\MedicineBatch;
use App\Models\PrescriptionItem;
use App\Models\ServicePrice;
use App\Services\Billing\InvoiceBuilder;
use App\Services\Billing\InvoiceService;
use App\Services\Opd\OpdClock;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/Helpers.php';

beforeEach(fn () => config()->set('inertia.testing.page_paths', [resource_path('js/pages')]));

/** A draft with the consultation line, opened over HTTP. */
function draftFor($test, $user, $encounter): Invoice
{
    $test->actingAs($user)->post(route('billing.invoices.store'), ['encounter_id' => $encounter->id])->assertRedirect();

    return Invoice::query()->where('encounter_id', $encounter->id)->latest('id')->firstOrFail();
}

it('opens a draft for an encounter with the proposed lines and audits it', function () {
    $user = billingStaff();
    $encounter = billableEncounter();

    $response = $this->actingAs($user)->post(route('billing.invoices.store'), ['encounter_id' => $encounter->id]);

    $invoice = Invoice::query()->sole();
    $response->assertRedirect(route('billing.invoices.edit', $invoice));
    expect($invoice->status)->toBe(InvoiceStatus::Draft)
        ->and($invoice->invoice_no)->toBeNull()
        ->and($invoice->subtotal_paise)->toBe(30000)
        ->and($invoice->total_paise)->toBe(30000)
        ->and($invoice->items()->sole()->only(['kind', 'source_type', 'source_id', 'amount_paise']))
        ->toBe(['kind' => InvoiceItemKind::Consultation, 'source_type' => 'encounter', 'source_id' => $encounter->id, 'amount_paise' => 30000]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.invoice.created', 'entity_id' => (string) $invoice->id, 'user_id' => $user->id]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.invoice.line.added', 'entity_id' => (string) $invoice->id]);

    $this->get(route('billing.invoices.edit', $invoice))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('hms/billing/InvoiceEdit')
        ->where('invoice.status', 'draft')
        ->where('invoice.total_paise', 30000)
        ->has('items', 1)
        ->where('can.issue', true));
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.invoice.viewed', 'entity_id' => (string) $invoice->id]);
});

it('prices the consultation from the doctor row before the default', function () {
    $encounter = billableEncounter();
    ServicePrice::factory()->create(['branch_id' => $encounter->branch_id, 'kind' => 'consultation', 'ref_id' => $encounter->doctor_id, 'label' => 'Consultation (senior)', 'price_paise' => 55000]);
    $user = billingStaff();
    $this->actingAs($user);

    $invoice = app(InvoiceService::class)->createForEncounter($user, $encounter);

    expect($invoice->items()->sole()->amount_paise)->toBe(55000)->and($invoice->total_paise)->toBe(55000);
});

it('requires a signed consultation before the consultation fee can be billed', function () {
    $user = billingStaff();
    $encounter = billableEncounter(signed: false);

    $this->actingAs($user)->post(route('billing.invoices.store'), ['encounter_id' => $encounter->id, 'sources' => ['encounter:'.$encounter->id]])
        ->assertSessionHasErrors(['sources' => 'Available once the doctor signs the consultation.']);
    expect(Invoice::query()->count())->toBe(0);

    $candidate = app(InvoiceBuilder::class)->candidates($encounter)[0];
    expect($candidate['available'])->toBeFalse()->and($candidate['source_type'])->toBe('encounter');
});

it('never puts one source on two non-cancelled invoices', function () {
    $user = billingStaff();
    $encounter = billableEncounter();
    $service = app(InvoiceService::class);
    $this->actingAs($user);
    $first = $service->issue($user, $service->createForEncounter($user, $encounter));

    $this->post(route('billing.invoices.store'), ['encounter_id' => $encounter->id, 'sources' => ['encounter:'.$encounter->id]])
        ->assertSessionHasErrors('sources');
    expect(Invoice::query()->count())->toBe(1);

    // Adding it to another draft of the same visit is refused too.
    $draft = $service->createForEncounter($user, $encounter, []);
    expect(fn () => $service->addSources($user, $draft, ['encounter:'.$encounter->id]))->toThrow(ValidationException::class);

    // A cancelled invoice frees the source.
    $service->cancel($user, $first, 'Synthetic: wrong patient picked');
    $service->addSources($user, $draft, ['encounter:'.$encounter->id]);
    expect($draft->refresh()->total_paise)->toBe(30000);
});

it('refuses source keys from another visit or of an unknown type', function () {
    $user = billingStaff();
    $encounter = billableEncounter();
    $other = billableEncounter();
    $this->actingAs($user);
    $draft = app(InvoiceService::class)->createForEncounter($user, $encounter, []);

    $this->put(route('billing.invoices.update', $draft), ['sources' => ['encounter:'.$other->id]])->assertSessionHasErrors('sources');
    $this->put(route('billing.invoices.update', $draft), ['sources' => ['patient:'.$encounter->patient_id]])->assertSessionHasErrors('sources');
    $this->put(route('billing.invoices.update', $draft), ['sources' => ['encounter:1; drop']])->assertSessionHasErrors('sources.0');
    expect($draft->items()->count())->toBe(0);
});

it('proposes uncancelled lab tests and dispensed medicines, priced', function () {
    $user = billingStaff();
    $encounter = billableEncounter();
    $consultation = $encounter->consultation;
    $order = LabOrder::factory()->create(['consultation_id' => $consultation->id]);
    $priced = LabOrderItem::factory()->create(['lab_order_id' => $order->id]);
    $unpriced = LabOrderItem::factory()->create(['lab_order_id' => $order->id]);
    LabOrderItem::factory()->status(LabItemStatus::Cancelled)->create(['lab_order_id' => $order->id]);
    ServicePrice::factory()->create(['kind' => 'lab_test', 'ref_id' => $priced->lab_test_id, 'label' => 'CBC', 'price_paise' => 45000]);

    $rxItem = PrescriptionItem::factory()->create();
    $batch = MedicineBatch::factory()->create();
    $dispensing = Dispensing::factory()->create(['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'prescription_id' => $rxItem->prescription_id]);
    $dispensed = DispensingItem::create([
        'branch_id' => $encounter->branch_id, 'dispensing_id' => $dispensing->id, 'prescription_item_id' => $rxItem->id,
        'medicine_id' => $batch->medicine_id, 'medicine_batch_id' => $batch->id, 'quantity' => 10, 'unit_price_paise' => 250, 'line_total_paise' => 2500,
    ]);

    $keyed = collect(app(InvoiceBuilder::class)->candidates($encounter))->keyBy('key');
    expect($keyed->keys()->all())->toEqualCanonicalizing(['encounter:'.$encounter->id, 'lab_order_item:'.$priced->id, 'lab_order_item:'.$unpriced->id, 'dispensing_item:'.$dispensed->id])
        ->and($keyed['lab_order_item:'.$priced->id]['amount_paise'])->toBe(45000)
        ->and($keyed['lab_order_item:'.$unpriced->id]['available'])->toBeFalse()
        ->and($keyed['dispensing_item:'.$dispensed->id]['amount_paise'])->toBe(2500)
        ->and($keyed['dispensing_item:'.$dispensed->id]['quantity'])->toBe(10);

    $this->actingAs($user);
    $invoice = app(InvoiceService::class)->createForEncounter($user, $encounter);
    expect($invoice->items()->count())->toBe(3)->and($invoice->total_paise)->toBe(30000 + 45000 + 2500);
    expect(app(InvoiceBuilder::class)->proposals($encounter))->toBe([]);
});

it('refuses to issue when a billed lab test was cancelled after it was added', function () {
    $user = billingStaff();
    $encounter = billableEncounter();
    $order = LabOrder::factory()->create(['consultation_id' => $encounter->consultation->id]);
    $item = LabOrderItem::factory()->create(['lab_order_id' => $order->id]);
    ServicePrice::factory()->create(['kind' => 'lab_test', 'ref_id' => $item->lab_test_id, 'label' => 'CBC', 'price_paise' => 45000]);
    $this->actingAs($user);
    $invoice = app(InvoiceService::class)->createForEncounter($user, $encounter);
    LabOrderItem::query()->whereKey($item->id)->update(['status' => LabItemStatus::Cancelled->value]);

    $this->post(route('billing.invoices.issue', $invoice))->assertSessionHasErrors('invoice');
    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Draft);
});

it('adds and removes hand-entered lines with strict rupee prices', function () {
    $user = billingStaff();
    $invoice = draftFor($this, $user, billableEncounter());

    $this->post(route('billing.invoices.lines.store', $invoice), ['description' => 'Dressing', 'quantity' => 2, 'unit_price' => '150.50'])->assertSessionHasNoErrors();
    $line = $invoice->items()->where('kind', 'other')->sole();
    expect($line->amount_paise)->toBe(30100)->and($invoice->refresh()->total_paise)->toBe(60100);

    foreach (['12.345', '-1', '1,000', 'abc'] as $bad) {
        $this->post(route('billing.invoices.lines.store', $invoice), ['description' => 'Dressing', 'quantity' => 1, 'unit_price' => $bad])->assertSessionHasErrors('unit_price');
    }
    $this->post(route('billing.invoices.lines.store', $invoice), ['description' => '', 'quantity' => 0, 'unit_price' => '1'])->assertSessionHasErrors(['description', 'quantity']);

    $this->delete(route('billing.invoices.lines.destroy', [$invoice, $line]))->assertSessionHasNoErrors();
    expect($invoice->refresh()->total_paise)->toBe(30000);
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.invoice.line.removed', 'entity_id' => (string) $invoice->id]);
});

it('refuses to remove a line of another invoice through this invoice', function () {
    $user = billingStaff();
    $a = draftFor($this, $user, billableEncounter());
    $b = draftFor($this, $user, billableEncounter());

    $this->delete(route('billing.invoices.lines.destroy', [$a, $b->items()->first()]))->assertNotFound();
    expect($b->items()->count())->toBe(1);
});

it('applies a discount only with a reason and never above the subtotal', function () {
    $user = billingStaff();
    $invoice = draftFor($this, $user, billableEncounter());

    $this->put(route('billing.invoices.discount', $invoice), ['discount' => '50'])->assertSessionHasErrors('discount_reason');
    $this->put(route('billing.invoices.discount', $invoice), ['discount' => '50', 'discount_reason' => '   '])->assertSessionHasErrors('discount_reason');
    $this->put(route('billing.invoices.discount', $invoice), ['discount' => '300.01', 'discount_reason' => 'Staff family'])->assertSessionHasErrors('discount');
    $this->put(route('billing.invoices.discount', $invoice), ['discount' => '5.5.5', 'discount_reason' => 'Staff family'])->assertSessionHasErrors('discount');
    expect($invoice->refresh()->discount_paise)->toBe(0);

    $this->put(route('billing.invoices.discount', $invoice), ['discount' => '50', 'discount_reason' => 'Staff family'])->assertSessionHasNoErrors();
    expect($invoice->refresh()->only(['discount_paise', 'total_paise', 'discount_reason']))->toBe(['discount_paise' => 5000, 'total_paise' => 25000, 'discount_reason' => 'Staff family']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.invoice.discount.set', 'entity_id' => (string) $invoice->id, 'reason' => 'Staff family']);

    // Removing the only line would leave the discount above the subtotal.
    $this->delete(route('billing.invoices.lines.destroy', [$invoice, $invoice->items()->first()]))->assertSessionHasErrors('item');
});

it('issues a draft: numbers it, freezes its lines and audits it', function () {
    $user = billingStaff();
    $invoice = draftFor($this, $user, billableEncounter());

    $this->post(route('billing.invoices.issue', $invoice))->assertRedirect(route('billing.invoices.show', $invoice));

    $invoice->refresh();
    expect($invoice->status)->toBe(InvoiceStatus::Issued)
        ->and($invoice->invoice_no)->toMatch('#^INV/\d{4}/000001$#')
        ->and($invoice->issued_by)->toBe($user->id)
        ->and($invoice->issued_at)->not->toBeNull();
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.invoice.issued', 'entity_id' => (string) $invoice->id]);

    $item = $invoice->items()->first();
    $this->post(route('billing.invoices.lines.store', $invoice), ['description' => 'Extra', 'quantity' => 1, 'unit_price' => '10'])->assertSessionHasErrors('invoice');
    $this->delete(route('billing.invoices.lines.destroy', [$invoice, $item]))->assertSessionHasErrors('invoice');
    $this->put(route('billing.invoices.discount', $invoice), ['discount' => '10', 'discount_reason' => 'Late'])->assertSessionHasErrors('invoice');
    $this->post(route('billing.invoices.issue', $invoice))->assertSessionHasErrors('invoice');
    expect($invoice->items()->count())->toBe(1)->and($invoice->refresh()->total_paise)->toBe(30000)
        ->and($invoice->invoice_no)->toEndWith('000001');

    // The edit page sends an issued invoice to its read-only view.
    $this->get(route('billing.invoices.edit', $invoice))->assertRedirect(route('billing.invoices.show', $invoice));
    $this->get(route('billing.invoices.show', $invoice))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('hms/billing/InvoiceShow')
        ->where('invoice.invoice_no', $invoice->invoice_no)
        ->where('invoice.balance_paise', 30000)
        ->where('can.pay', true)
        ->where('can.edit', false));
});

it('refuses to issue an empty or zero-total draft', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $empty = app(InvoiceService::class)->createForEncounter($user, billableEncounter(), []);
    $this->post(route('billing.invoices.issue', $empty))->assertSessionHasErrors('invoice');

    $zero = draftFor($this, $user, billableEncounter());
    $this->put(route('billing.invoices.discount', $zero), ['discount' => '300', 'discount_reason' => 'Full waiver'])->assertSessionHasNoErrors();
    $this->post(route('billing.invoices.issue', $zero))->assertSessionHasErrors('invoice');
    expect($zero->refresh()->status)->toBe(InvoiceStatus::Draft);
});

it('cancels a draft or an unpaid issued invoice with a reason, never one with payments', function () {
    $user = billingStaff();
    $draft = draftFor($this, $user, billableEncounter());
    $this->post(route('billing.invoices.cancel', $draft), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post(route('billing.invoices.cancel', $draft), ['reason' => 'Synthetic: duplicate draft'])->assertRedirect(route('billing.invoices.show', $draft));
    expect($draft->refresh()->status)->toBe(InvoiceStatus::Cancelled)->and($draft->cancel_reason)->toBe('Synthetic: duplicate draft');
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.invoice.cancelled', 'entity_id' => (string) $draft->id]);
    $this->post(route('billing.invoices.cancel', $draft), ['reason' => 'again'])->assertSessionHasErrors('invoice');

    $unpaid = issuedInvoice($user);
    $this->post(route('billing.invoices.cancel', $unpaid), ['reason' => 'Synthetic: billed in error'])->assertSessionHasNoErrors();
    expect($unpaid->refresh()->status)->toBe(InvoiceStatus::Cancelled);

    $paid = issuedInvoice($user);
    payInvoice($user, $paid, 1000);
    $this->post(route('billing.invoices.cancel', $paid), ['reason' => 'Synthetic: change of mind'])->assertSessionHasErrors('invoice');
    expect($paid->refresh()->status)->toBe(InvoiceStatus::Issued);
});

it('keeps the lines of a cancelled invoice but frees their sources', function () {
    $user = billingStaff();
    $encounter = billableEncounter();
    $draft = draftFor($this, $user, $encounter);
    $this->post(route('billing.invoices.cancel', $draft), ['reason' => 'Synthetic: redo'])->assertSessionHasNoErrors();

    expect(InvoiceItem::query()->where('invoice_id', $draft->id)->count())->toBe(1)
        ->and(app(InvoiceBuilder::class)->proposals($encounter))->toHaveCount(1);
});

it('lists and searches invoices by number or UHID, filtered by status', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $issued = issuedInvoice($user);
    $draftEncounter = billableEncounter();
    app(InvoiceService::class)->createForEncounter($user, $draftEncounter);
    $uhid = $draftEncounter->patient->uhid;

    $this->get(route('billing.invoices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('hms/billing/InvoiceList')->has('invoices.data', 2));
    $this->get(route('billing.invoices.index', ['status' => 'issued']))->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1)
        ->where('invoices.data.0.invoice_no', $issued->invoice_no)->where('invoices.data.0.balance_paise', 30000));
    $this->get(route('billing.invoices.index', ['q' => $issued->invoice_no]))->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1));
    $this->get(route('billing.invoices.index', ['q' => $uhid]))->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1)->where('invoices.data.0.uhid', $uhid));
    $this->get(route('billing.invoices.index', ['status' => 'paid']))->assertSessionHasErrors('status');
});

it('finds encounters to bill by UHID or token, billable ones first', function () {
    $user = billingStaff();
    $unsigned = billableEncounter(signed: false);
    $billable = billableEncounter();

    $this->actingAs($user)->get(route('billing.invoices.create-for-encounter'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('hms/billing/NewInvoice')
        ->has('encounters', 2)
        ->where('encounters.0.id', $billable->id)
        ->where('encounters.0.billable', true)
        ->where('encounters.1.billable', false));

    $this->get(route('billing.invoices.create-for-encounter', ['q' => $unsigned->patient->uhid]))
        ->assertInertia(fn (Assert $page) => $page->has('encounters', 1)->where('encounters.0.id', $unsigned->id));
    $clock = app(OpdClock::class);
    Encounter::query()->whereKey($billable->id)->update(['token_no' => 7, 'token_date' => $clock->storedDate($clock->today())]);
    foreach (['T-07', 't7', '7'] as $token) {
        $this->get(route('billing.invoices.create-for-encounter', ['q' => $token]))
            ->assertInertia(fn (Assert $page) => $page->has('encounters', 1)->where('encounters.0.id', $billable->id)->where('encounters.0.token', 'T-07'));
    }
});
