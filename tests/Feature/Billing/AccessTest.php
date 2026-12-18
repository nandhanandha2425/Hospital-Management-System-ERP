<?php

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\ServicePrice;
use App\Models\User;
use App\Services\Billing\InvoiceService;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/Helpers.php';

beforeEach(fn () => config()->set('inertia.testing.page_paths', [resource_path('js/pages')]));

it('refuses every billing screen and action to clinical and front-desk roles', function (string $role) {
    $owner = billingStaff();
    $this->actingAs($owner);
    $encounter = billableEncounter();
    $invoice = issuedInvoice($owner);
    $payment = payInvoice($owner, $invoice, 1000);
    $draft = app(InvoiceService::class)->createForEncounter($owner, $encounter);
    $intruder = billingStaff([$role]);
    $this->actingAs($intruder);

    $this->get(route('billing.invoices.index'))->assertForbidden();
    $this->get(route('billing.invoices.create-for-encounter'))->assertForbidden();
    $this->post(route('billing.invoices.store'), ['encounter_id' => $encounter->id])->assertForbidden();
    $this->get(route('billing.invoices.show', $invoice))->assertForbidden();
    $this->get(route('billing.invoices.print', $invoice))->assertForbidden();
    $this->get(route('billing.invoices.edit', $draft))->assertForbidden();
    $this->put(route('billing.invoices.discount', $draft), ['discount' => '1', 'discount_reason' => 'x'])->assertForbidden();
    $this->post(route('billing.invoices.lines.store', $draft), ['description' => 'x', 'quantity' => 1, 'unit_price' => '1'])->assertForbidden();
    $this->post(route('billing.invoices.issue', $draft))->assertForbidden();
    $this->post(route('billing.invoices.cancel', $draft), ['reason' => 'x'])->assertForbidden();
    $this->post(route('billing.payments.store', $invoice), ['amount' => '1', 'method' => 'cash'])->assertForbidden();
    $this->get(route('billing.receipts.show', $payment))->assertForbidden();
    $this->post(route('billing.fee.waive', billableEncounter()), ['reason' => 'Synthetic reason'])->assertForbidden();
    $this->get(route('billing.prices.index'))->assertForbidden();
    $this->get(route('dashboard.billing'))->assertForbidden();

    expect($draft->refresh()->status->value)->toBe('draft')->and(Payment::query()->count())->toBe(1);
})->with(['doctor', 'nurse', 'lab_technician', 'pharmacist', 'receptionist']);

it('lets billing staff record payments but not manage prices; admin manages prices', function () {
    $billing = billingStaff();
    $this->actingAs($billing)->get(route('billing.prices.index'))->assertForbidden();
    $this->put(route('billing.prices.update'), ['kind' => 'consultation', 'price' => '500'])->assertForbidden();

    $admin = billingStaff(['admin']);
    $doctor = billingStaff(['doctor']);
    $this->actingAs($admin)->get(route('billing.prices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('hms/billing/PriceList')
        ->where('consultation.0.ref_id', null)
        ->where('consultation.1.ref_id', $doctor->id));

    $this->put(route('billing.prices.update'), ['kind' => 'consultation', 'ref_id' => $doctor->id, 'price' => '450.50'])->assertSessionHasNoErrors();
    $price = ServicePrice::query()->where('ref_id', $doctor->id)->sole();
    expect($price->price_paise)->toBe(45050);
    $this->assertDatabaseHas('audit_logs', ['action' => 'billing.price.updated', 'entity_id' => (string) $price->id, 'user_id' => $admin->id]);

    $this->put(route('billing.prices.update'), ['kind' => 'consultation', 'ref_id' => $doctor->id, 'price' => '400'])->assertSessionHasNoErrors();
    expect($price->refresh()->price_paise)->toBe(40000)->and(ServicePrice::query()->count())->toBe(1);

    $this->put(route('billing.prices.update'), ['kind' => 'consultation', 'price' => '4.005'])->assertSessionHasErrors('price');
    $this->put(route('billing.prices.update'), ['kind' => 'other', 'price' => '100'])->assertSessionHasErrors('label');
    $this->put(route('billing.prices.update'), ['kind' => 'other', 'label' => 'Dressing', 'price' => '100'])->assertSessionHasNoErrors();
});

it('refuses a price for a doctor or lab test outside the branch even with a label', function () {
    $admin = billingStaff(['admin']);
    $foreignDoctor = billingStaff(['doctor'], billingBranch('BR2'));
    $receptionist = billingStaff(['receptionist']);

    $this->actingAs($admin)->put(route('billing.prices.update'), ['kind' => 'consultation', 'ref_id' => $foreignDoctor->id, 'label' => 'Visiting', 'price' => '100'])
        ->assertSessionHasErrors('ref_id');
    $this->put(route('billing.prices.update'), ['kind' => 'consultation', 'ref_id' => $receptionist->id, 'label' => 'Not a doctor', 'price' => '100'])
        ->assertSessionHasErrors('ref_id');
    $this->put(route('billing.prices.update'), ['kind' => 'lab_test', 'ref_id' => 999999, 'label' => 'Ghost test', 'price' => '100'])
        ->assertSessionHasErrors('ref_id');
    expect(ServicePrice::query()->count())->toBe(0);
});

it('returns 404 for invoices, receipts and encounters of another branch', function () {
    $br2 = billingBranch('BR2');
    $other = billingStaff(['billing'], $br2);
    $this->actingAs($other);
    $foreignEncounter = billableEncounter($br2);
    $invoice = issuedInvoice($other, billableEncounter($br2));
    $payment = payInvoice($other, $invoice, 1000);
    $draft = app(InvoiceService::class)->createForEncounter($other, $foreignEncounter);

    $user = billingStaff();
    $this->actingAs($user);
    $this->get(route('billing.invoices.show', $invoice))->assertNotFound();
    $this->get(route('billing.invoices.print', $invoice))->assertNotFound();
    $this->get(route('billing.invoices.edit', $draft))->assertNotFound();
    $this->post(route('billing.invoices.issue', $draft))->assertNotFound();
    $this->post(route('billing.invoices.cancel', $draft), ['reason' => 'Synthetic reason'])->assertNotFound();
    $this->delete(route('billing.invoices.lines.destroy', [$draft, $draft->items()->withoutGlobalScopes()->first()]))->assertNotFound();
    $this->post(route('billing.payments.store', $invoice), ['amount' => '1', 'method' => 'cash'])->assertNotFound();
    $this->get(route('billing.receipts.show', $payment))->assertNotFound();
    $this->post(route('billing.invoices.store'), ['encounter_id' => $foreignEncounter->id])->assertNotFound();
    $this->post(route('billing.fee.waive', $foreignEncounter), ['reason' => 'Synthetic reason'])->assertNotFound();
    $this->get(route('billing.invoices.index'))->assertInertia(fn (Assert $page) => $page->has('invoices.data', 0));

    expect(Invoice::acrossBranches()->count())->toBe(2)->and(Payment::acrossBranches()->count())->toBe(1);
});

it('writes audit rows without patient names or mobiles, and the chain verifies', function () {
    $user = billingStaff();
    $admin = billingStaff(['admin']);
    $this->actingAs($admin)->put(route('billing.prices.update'), ['kind' => 'other', 'label' => 'Dressing', 'price' => '100']);

    $this->actingAs($user);
    $encounter = billableEncounter();
    $this->post(route('billing.invoices.store'), ['encounter_id' => $encounter->id]);
    $invoice = Invoice::query()->sole();
    $this->post(route('billing.invoices.lines.store', $invoice), ['description' => 'Dressing', 'quantity' => 1, 'unit_price' => '50']);
    $this->put(route('billing.invoices.discount', $invoice), ['discount' => '10', 'discount_reason' => 'Synthetic goodwill']);
    $this->post(route('billing.invoices.issue', $invoice));
    $this->post(route('billing.payments.store', $invoice), ['amount' => '340', 'method' => 'upi', 'reference' => 'UPI-SYNTH-9']);
    $this->get(route('billing.invoices.show', $invoice));
    $this->get(route('billing.receipts.show', Payment::query()->sole()));
    $this->post(route('billing.fee.waive', billableEncounter()), ['reason' => 'Synthetic hardship']);

    $actions = AuditLog::query()->where('action', 'like', 'billing.%')->pluck('action')->unique()->values()->all();
    expect($actions)->toContain('billing.invoice.created', 'billing.invoice.line.added', 'billing.invoice.discount.set', 'billing.invoice.issued',
        'billing.payment.recorded', 'billing.invoice.viewed', 'billing.receipt.viewed', 'billing.fee.waived', 'billing.price.updated');

    $patients = Patient::query()->get(['name', 'mobile']);
    foreach (AuditLog::query()->where('action', 'like', 'billing.%')->get() as $row) {
        foreach ($patients as $patient) {
            $text = json_encode($row->metadata).' '.$row->reason;
            expect($text)->not->toContain($patient->name);
            if ($patient->mobile) {
                expect($text)->not->toContain($patient->mobile);
            }
        }
    }
    $this->artisan('audit:verify')->assertSuccessful();
});

it('shows the billing dashboard with collections by method and the queues', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $paid = issuedInvoice($user);
    payInvoice($user, $paid, 10000);
    payInvoice($user, $paid, 5000, 'upi', 'UPI-1');
    $settled = issuedInvoice($user);
    payInvoice($user, $settled, 30000, 'card', 'SLIP-1');
    app(InvoiceService::class)->createForEncounter($user, billableEncounter());
    billableEncounter(); // signed, fee pending, not billed yet

    $this->get(route('dashboard.billing'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('dashboards/Billing')
        ->where('stats.collections.cash', ['count' => 1, 'total_paise' => 10000])
        ->where('stats.collections.upi', ['count' => 1, 'total_paise' => 5000])
        ->where('stats.collections.card', ['count' => 1, 'total_paise' => 30000])
        ->where('stats.collections.other', ['count' => 0, 'total_paise' => 0])
        ->where('stats.collected_today_paise', 45000)
        ->where('stats.awaiting_payment', 1)
        ->where('stats.drafts', 1)
        // Pending + signed: the part-paid visit, the draft's visit and the unbilled one (the settled one is paid).
        ->where('stats.fees_pending', 3));

    $this->actingAs(billingStaff(['admin']))->get(route('dashboard.billing'))->assertForbidden();
});

it('counts an approved refund as reopening the balance on the dashboard', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $invoice = issuedInvoice($user);
    $payment = payInvoice($user, $invoice, 30000);
    $refund = Refund::factory()->create(['branch_id' => $invoice->branch_id, 'payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'amount_paise' => 1000, 'requested_by' => $user->id]);

    $this->get(route('dashboard.billing'))->assertInertia(fn (Assert $page) => $page->where('stats.awaiting_payment', 0));
    $refund->update(['status' => 'approved', 'decided_by' => billingStaff(['admin'])->id, 'decided_at' => now(), 'refund_method' => 'cash']);
    $this->get(route('dashboard.billing'))->assertInertia(fn (Assert $page) => $page->where('stats.awaiting_payment', 1));
});

it('sends a billing user home to the billing dashboard', function () {
    $user = User::factory()->withRoles('billing')->inBranch(billingBranch())->create();

    $this->actingAs($user)->get('/home')->assertRedirect('/dashboards/billing');
});
