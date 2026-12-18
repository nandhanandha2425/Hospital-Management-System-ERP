<?php

use App\Enums\InvoiceStatus;
use App\Enums\RefundStatus;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Patient;
use App\Services\Billing\InvoiceTotals;
use App\Services\Billing\OutstandingReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    // Mid-day hospital time so "days ago" does not straddle midnight in Asia/Kolkata.
    $this->travelTo(CarbonImmutable::parse('2026-12-18 06:30:00', 'UTC'));
    $this->w = refundWorld();
});

function reportFor($user, ?string $uhid = null): array
{
    refundActor($user);

    return app(OutstandingReport::class)->build($uhid);
}

it('lists only issued invoices with a positive balance, aged into 0-30 / 31-60 / 61+ buckets', function () {
    $fresh = refundInvoice(10000, attrs: ['issued_at' => now()]);
    $aged30 = refundInvoice(20000, attrs: ['issued_at' => now()->subDays(30)]);
    $aged31 = refundInvoice(30000, attrs: ['issued_at' => now()->subDays(31)]);
    $aged60 = refundInvoice(40000, attrs: ['issued_at' => now()->subDays(60)]);
    $aged61 = refundInvoice(50000, attrs: ['issued_at' => now()->subDays(61)]);
    refundPayment($aged61, 20000);

    $paidUp = refundInvoice(7000);
    refundPayment($paidUp, 7000);
    refundInvoice(9000, InvoiceStatus::Draft);
    refundInvoice(9000, InvoiceStatus::Cancelled);

    $report = reportFor($this->w['billing']);
    $invoices = collect($report['patients'][0]['invoices'])->keyBy('id');

    expect($report['totals']['invoices'])->toBe(5)
        ->and($invoices->has((string) $paidUp->id))->toBeFalse()
        ->and($invoices[(string) $fresh->id]['age_days'])->toBe(0)
        ->and($invoices[(string) $fresh->id]['bucket'])->toBe('0_30')
        ->and($invoices[(string) $aged30->id]['bucket'])->toBe('0_30')
        ->and($invoices[(string) $aged31->id]['bucket'])->toBe('31_60')
        ->and($invoices[(string) $aged60->id]['bucket'])->toBe('31_60')
        ->and($invoices[(string) $aged61->id]['age_days'])->toBe(61)
        ->and($invoices[(string) $aged61->id]['bucket'])->toBe('61_plus')
        ->and($invoices[(string) $aged61->id]['balance_paise'])->toBe(30000)
        ->and($report['totals']['buckets'])->toBe(['0_30' => 30000, '31_60' => 70000, '61_plus' => 30000])
        ->and($report['totals']['balance_paise'])->toBe(130000)
        ->and($report['patients'][0]['oldest_age_days'])->toBe(61);
});

it('adds approved refunds back to the balance but ignores requested and rejected ones', function () {
    $invoice = refundInvoice(50000);
    $payment = refundPayment($invoice, 50000);

    expect(reportFor($this->w['billing'])['totals']['invoices'])->toBe(0);

    refundRow($payment, 5000, RefundStatus::Requested);
    refundRow($payment, 7000, RefundStatus::Rejected);
    expect(reportFor($this->w['billing'])['totals']['invoices'])->toBe(0);

    refundRow($payment, 12000, RefundStatus::Approved);
    $row = reportFor($this->w['billing'])['patients'][0]['invoices'][0];

    expect($row)->toMatchArray([
        'total_paise' => 50000,
        'paid_paise' => 50000,
        'refunded_paise' => 12000,
        'net_paid_paise' => 38000,
        'balance_paise' => 12000,
    ]);
    // Parity with billing-core's single source of truth.
    expect(InvoiceTotals::for($invoice)->balance())->toBe($row['balance_paise']);
});

it('groups per patient, searches by UHID and never exposes phone or address', function () {
    refundInvoice(10000);
    $other = Patient::factory()->create(['branch_id' => $this->w['branch']->id, 'uhid' => 'BR1-777001']);
    Invoice::factory()->create([
        'branch_id' => $this->w['branch']->id, 'patient_id' => $other->id, 'status' => InvoiceStatus::Issued,
        'invoice_no' => 'INV/2026/777001', 'subtotal_paise' => 25000, 'total_paise' => 25000, 'issued_at' => now(),
    ]);

    expect(reportFor($this->w['billing'])['totals']['patients'])->toBe(2);

    $found = reportFor($this->w['billing'], 'br1-7770%_');
    expect($found['search'])->toBe('BR1-7770')
        ->and($found['patients'])->toHaveCount(1)
        ->and($found['patients'][0]['patient'])->toBe(['id' => (string) $other->id, 'uhid' => 'BR1-777001', 'name' => $other->name])
        ->and(json_encode($found))->not->toContain((string) $other->mobile)
        ->and(json_encode($found))->not->toContain('address');
});

it('only reports the user\'s own branch', function () {
    $foreignBranch = refundForeignPayment()->branch_id;
    Auth::forgetUser();
    Invoice::factory()->create([
        'branch_id' => $foreignBranch, 'status' => InvoiceStatus::Issued, 'invoice_no' => 'INV/2026/900002',
        'subtotal_paise' => 40000, 'total_paise' => 40000, 'issued_at' => now(),
    ]);
    refundInvoice(10000);

    $report = reportFor($this->w['billing']);
    expect($report['totals']['invoices'])->toBe(1)->and($report['totals']['balance_paise'])->toBe(10000);
});

it('serves the page to billing.invoices.view, audits it, and denies everyone else', function (string $who, int $status) {
    refundInvoice(10000);

    $response = $this->actingAs($this->w[$who])->get(route('billing.outstanding', ['uhid' => 'BR1']));
    $response->assertStatus($status);

    if ($status === 200) {
        $response->assertInertia(fn (Assert $page) => $page->component('hms/billing/Outstanding')
            ->where('totals.invoices', 1)
            ->has('patients.0.invoices.0.age_days'));
        expect(AuditLog::query()->where('action', 'billing.outstanding.viewed')->count())->toBe(1);
    } else {
        expect(AuditLog::query()->where('action', 'billing.outstanding.viewed')->count())->toBe(0);
    }
})->with([
    'billing' => ['billing', 200],
    'admin' => ['admin', 403],
    'doctor' => ['doctor', 403],
    'nurse' => ['nurse', 403],
    'lab' => ['lab', 403],
    'pharmacist' => ['pharmacist', 403],
    'receptionist' => ['receptionist', 403],
]);
