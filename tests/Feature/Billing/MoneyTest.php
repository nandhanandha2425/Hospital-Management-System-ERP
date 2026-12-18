<?php

use App\Enums\RefundStatus;
use App\Models\Invoice;
use App\Models\Refund;
use App\Services\Billing\InvoiceTotals;
use App\Services\Billing\Money;
use App\Services\Billing\NumberSequence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

/* ---- rupees <-> paise ---- */

it('converts strict rupee strings to paise', function (string $rupees, int $paise) {
    expect(Money::rupeesToPaise($rupees))->toBe($paise);
})->with([
    ['0', 0],
    ['1', 100],
    ['0.5', 50],
    ['0.05', 5],
    ['1234.5', 123450],
    ['1234.50', 123450],
    ['99999999.99', 9_999_999_999],
    ['007', 700],
]);

it('refuses anything that is not a strict rupee amount', function (mixed $input) {
    expect(Money::isValidRupees($input))->toBeFalse();
    if (is_string($input)) {
        expect(fn () => Money::rupeesToPaise($input))->toThrow(InvalidArgumentException::class);
    }
})->with([
    '' => [''],
    'negative' => ['-1'],
    'plus sign' => ['+1'],
    'three decimals' => ['1.005'],
    'trailing dot' => ['1.'],
    'leading dot' => ['.5'],
    'comma grouping' => ['1,000'],
    'spaces' => [' 10'],
    'trailing newline' => ["12\n"],
    'exponent' => ['1e3'],
    'currency prefix' => ['Rs 10'],
    'too large' => ['100000000'],
    'a float' => [12.5],
    'an int' => [12],
    'null' => [null],
]);

it('formats paise with Indian digit grouping', function (int $paise, string $text) {
    expect(Money::format($paise))->toBe($text);
})->with([
    [0, 'Rs 0.00'],
    [5, 'Rs 0.05'],
    [123450, 'Rs 1,234.50'],
    [100000, 'Rs 1,000.00'],
    [1234567_00, 'Rs 12,34,567.00'],
    [123456789_00, 'Rs 12,34,56,789.00'],
    [-5000, '-Rs 50.00'],
]);

/* ---- derived totals ---- */

it('derives paid, refunded, net paid and balance (only approved refunds count)', function (array $payments, array $refunds, int $paid, int $refunded, int $balance) {
    $t = InvoiceTotals::fromAmounts(10000, $payments, $refunds);

    expect($t->paid)->toBe($paid)->and($t->refunded)->toBe($refunded)
        ->and($t->netPaid())->toBe($paid - $refunded)->and($t->balance())->toBe($balance);
})->with([
    'nothing paid' => [[], [], 0, 0, 10000],
    'part paid' => [[4000], [], 4000, 0, 6000],
    'two payments settle it' => [[4000, 6000], [], 10000, 0, 0],
    'approved refund reopens the balance' => [[10000], [['amount' => 2500, 'status' => 'approved']], 10000, 2500, 2500],
    'requested refund does not count' => [[10000], [['amount' => 2500, 'status' => 'requested']], 10000, 0, 0],
    'rejected refund does not count' => [[10000], [['amount' => 2500, 'status' => RefundStatus::Rejected]], 10000, 0, 0],
    'mixed refunds' => [[6000, 4000], [
        ['amount' => 1000, 'status' => 'approved'],
        ['amount' => 2000, 'status' => 'rejected'],
        ['amount' => 3000, 'status' => 'requested'],
        ['amount' => 500, 'status' => 'approved'],
    ], 10000, 1500, 1500],
]);

it('derives the same totals from the database, counting approved refunds only', function () {
    $user = billingStaff();
    $this->actingAs($user);
    $invoice = issuedInvoice($user);
    $payment = payInvoice($user, $invoice, 30000);
    $approver = billingStaff(['admin']);
    foreach (['approved' => 1000, 'rejected' => 2000, 'requested' => 4000] as $status => $amount) {
        $refund = Refund::factory()->create(['branch_id' => $invoice->branch_id, 'payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'amount_paise' => $amount, 'requested_by' => $user->id]);
        $decision = ['status' => $status, 'decided_by' => $approver->id, 'decided_at' => now()];
        match ($status) {
            'approved' => $refund->update([...$decision, 'refund_method' => 'cash']),
            'rejected' => $refund->update([...$decision, 'decision_note' => 'Synthetic rejection note']),
            default => null,
        };
    }

    $t = InvoiceTotals::for($invoice->refresh());
    expect($t->toArray())->toMatchArray([
        'total_paise' => 30000, 'paid_paise' => 30000, 'refunded_paise' => 1000, 'net_paid_paise' => 29000, 'balance_paise' => 1000,
    ]);
    expect(InvoiceTotals::forInvoices([$invoice])[$invoice->id]->balance())->toBe(1000);
});

/* ---- number sequences ---- */

it('uses the Indian financial year of the hospital-local date (31 March vs 1 April)', function () {
    $seq = app(NumberSequence::class);

    // 31 Mar 2027 23:30 IST is still FY 2026; 1 Apr 2027 00:10 IST is FY 2027 (UTC is still 31 March then).
    expect($seq->fiscalYear(CarbonImmutable::parse('2027-03-31 23:30', 'Asia/Kolkata')))->toBe(2026)
        ->and($seq->fiscalYear(CarbonImmutable::parse('2027-03-31 18:40', 'UTC')))->toBe(2027)
        ->and($seq->fiscalYear(CarbonImmutable::parse('2027-04-01 00:10', 'Asia/Kolkata')))->toBe(2027)
        ->and($seq->fiscalYear(CarbonImmutable::parse('2026-12-18 12:00', 'Asia/Kolkata')))->toBe(2026)
        ->and($seq->fiscalYear(CarbonImmutable::parse('2026-01-15 12:00', 'Asia/Kolkata')))->toBe(2025);
});

it('hands out unique, incrementing numbers per series, branch and financial year', function () {
    $seq = app(NumberSequence::class);
    $br1 = billingBranch()->id;
    $br2 = billingBranch('BR2')->id;
    $march = CarbonImmutable::parse('2027-03-31 12:00', 'Asia/Kolkata');
    $april = CarbonImmutable::parse('2027-04-01 09:00', 'Asia/Kolkata');

    $numbers = DB::transaction(fn () => [
        $seq->next($br1, NumberSequence::INVOICE, $march),
        $seq->next($br1, NumberSequence::INVOICE, $march),
        $seq->next($br1, NumberSequence::RECEIPT, $march),
        $seq->next($br1, NumberSequence::INVOICE, $april),
        $seq->next($br2, NumberSequence::INVOICE, $march),
        $seq->next($br1, NumberSequence::INVOICE, $march),
    ]);

    expect($numbers)->toBe(['INV/2026/000001', 'INV/2026/000002', 'RCT/2026/000001', 'INV/2027/000001', 'INV/2026/000001', 'INV/2026/000003']);
});

it('does not burn a number when the transaction that took it rolls back', function () {
    $seq = app(NumberSequence::class);
    $branch = billingBranch()->id;
    try {
        DB::transaction(function () use ($seq, $branch) {
            $seq->next($branch, NumberSequence::INVOICE);
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }

    expect(DB::transaction(fn () => $seq->next($branch, NumberSequence::INVOICE)))->toEndWith('/000001');
});

it('lets two branches both issue their first invoice of the year', function () {
    $br2 = billingBranch('BR2');
    $u1 = billingStaff();
    $u2 = billingStaff(['billing'], $br2);

    $this->actingAs($u1);
    $a = issuedInvoice($u1);
    $this->actingAs($u2);
    $b = issuedInvoice($u2, billableEncounter($br2));

    expect($a->invoice_no)->toBe($b->invoice_no)->and($a->branch_id)->not->toBe($b->branch_id);
    expect(Invoice::acrossBranches()->whereNotNull('invoice_no')->count())->toBe(2);
});
