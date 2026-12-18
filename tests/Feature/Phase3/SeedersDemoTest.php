<?php

use App\Enums\InvoiceStatus;
use App\Enums\RefundStatus;
use App\Models\Dispensing;
use App\Models\DispensingItem;
use App\Models\Invoice;
use App\Models\MedicineBatch;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\StockMovement;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\Phase1DemoSeeder;
use Database\Seeders\Phase2DemoSeeder;
use Database\Seeders\Phase3DemoSeeder;

function seedPhase3Demo(): void
{
    test()->seed(DemoUsersSeeder::class);
    test()->seed(Phase1DemoSeeder::class);
    test()->seed(Phase2DemoSeeder::class);
    test()->seed(Phase3DemoSeeder::class);
}

it('skips with a message when the earlier demo data is absent', function () {
    $this->seed(Phase3DemoSeeder::class);

    expect(Invoice::acrossBranches()->count())->toBe(0)
        ->and(Dispensing::acrossBranches()->count())->toBe(0);
});

it('refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => app(Phase3DemoSeeder::class)->run())->toThrow(RuntimeException::class, 'refuses to run when APP_ENV=production');
});

it('seeds demo dispensings, invoices and refunds once', function () {
    seedPhase3Demo();
    $counts = [Dispensing::acrossBranches()->count(), Invoice::acrossBranches()->count(), Payment::acrossBranches()->count(), Refund::acrossBranches()->count(), StockMovement::acrossBranches()->count()];

    $this->seed(Phase3DemoSeeder::class);
    $this->seed(Phase2DemoSeeder::class);

    expect([Dispensing::acrossBranches()->count(), Invoice::acrossBranches()->count(), Payment::acrossBranches()->count(), Refund::acrossBranches()->count(), StockMovement::acrossBranches()->count()])->toBe($counts)
        ->and($counts[0])->toBe(2)
        ->and($counts[1])->toBe(6);

    $statuses = Invoice::acrossBranches()->pluck('status')->map(fn ($s) => $s->value)->all();
    expect($statuses)->toContain('draft')->and(array_count_values($statuses)['issued'])->toBe(5);
});

it('keeps stock and ledger consistent after dispensing, FEFO', function () {
    seedPhase3Demo();

    foreach (MedicineBatch::acrossBranches()->get() as $batch) {
        expect($batch->quantity_on_hand)->toBeGreaterThanOrEqual(0)
            ->and((int) StockMovement::acrossBranches()->where('medicine_batch_id', $batch->id)->sum('quantity'))->toBe($batch->quantity_on_hand);
    }

    foreach (DispensingItem::acrossBranches()->get() as $item) {
        expect($item->line_total_paise)->toBe($item->quantity * $item->unit_price_paise);
        $earlier = MedicineBatch::acrossBranches()->where('medicine_id', $item->medicine_id)->where('is_active', true)
            ->where('expiry_date', '<', $item->batch->expiry_date)->whereDate('expiry_date', '>', now()->toDateString())->get();
        // Any earlier-expiring batch that was skipped must have been emptied by this seeder.
        foreach ($earlier as $batch) {
            expect($batch->quantity_on_hand)->toBe(0);
        }
    }

    expect(StockMovement::acrossBranches()->where('type', 'dispense')->where('reference_type', 'dispensing')->count())->toBe(DispensingItem::acrossBranches()->count());
});

it('has one full and one partial prescription', function () {
    seedPhase3Demo();

    $dispensed = DispensingItem::acrossBranches()->get()->groupBy('prescription_item_id')->map->sum('quantity');
    $prescriptions = Dispensing::acrossBranches()->with('prescription.items')->get()->map->prescription;

    $states = $prescriptions->map(function ($prescription) use ($dispensed) {
        $done = $prescription->items->filter(function ($line) use ($dispensed) {
            $need = (int) array_sum(array_map('intval', explode('-', $line->frequency))) * $line->duration_days;

            return ($dispensed[$line->id] ?? 0) >= $need;
        })->count();

        return $done === $prescription->items->count() ? 'complete' : 'partial';
    })->sort()->values()->all();

    expect($states)->toBe(['complete', 'partial']);
});

it('keeps invoice totals, payments and numbering correct', function () {
    seedPhase3Demo();

    foreach (Invoice::acrossBranches()->with(['items', 'payments'])->get() as $invoice) {
        $sum = $invoice->items->sum('amount_paise');

        expect($invoice->subtotal_paise)->toBe($sum)
            ->and($invoice->total_paise)->toBe($sum - $invoice->discount_paise)
            ->and($invoice->discount_paise <= $invoice->subtotal_paise)->toBeTrue()
            ->and($invoice->payments->sum('amount_paise'))->toBeLessThanOrEqual($invoice->total_paise);

        if ($invoice->discount_paise > 0) {
            expect($invoice->discount_reason)->not->toBeEmpty();
        }

        foreach ($invoice->items as $item) {
            expect($item->amount_paise)->toBe($item->quantity * $item->unit_price_paise);
        }

        if ($invoice->status === InvoiceStatus::Draft) {
            expect($invoice->invoice_no)->toBeNull()->and($invoice->payments)->toHaveCount(0);
        } else {
            $year = $invoice->issued_at->setTimezone(config('app.timezone'))->month >= 4 ? $invoice->issued_at->year : $invoice->issued_at->year - 1;
            expect($invoice->invoice_no)->toMatch('/^INV\/'.$year.'\/\d{6}$/');
        }
    }

    $invoiceNos = Invoice::acrossBranches()->whereNotNull('invoice_no')->pluck('invoice_no');
    $receipts = Payment::acrossBranches()->pluck('receipt_no');

    expect($invoiceNos->unique())->toHaveCount($invoiceNos->count())
        ->and($receipts->unique())->toHaveCount($receipts->count());
    $receipts->each(fn ($no) => expect($no)->toMatch('/^RCT\/\d{4}\/\d{6}$/'));

    $paidStates = Invoice::acrossBranches()->with('payments')->where('status', 'issued')->get()->map(fn ($i) => match (true) {
        $i->payments->sum('amount_paise') === 0 => 'unpaid',
        $i->payments->sum('amount_paise') < $i->total_paise => 'partly',
        default => 'paid',
    })->unique()->all();

    expect($paidStates)->toContain('unpaid')->toContain('partly')->toContain('paid');
});

it('seeds refunds with a requester and approver who differ', function () {
    seedPhase3Demo();

    $refunds = Refund::acrossBranches()->get();

    expect($refunds->pluck('status')->map(fn ($s) => $s->value)->sort()->values()->all())->toBe(['approved', 'requested']);

    foreach ($refunds as $refund) {
        expect($refund->decided_by)->not->toBe($refund->requested_by)
            ->and($refund->amount_paise)->toBeGreaterThan(0)
            ->and($refund->amount_paise)->toBeLessThanOrEqual($refund->payment->amount_paise);

        if ($refund->status === RefundStatus::Approved) {
            expect($refund->decided_by)->not->toBeNull()->and($refund->refund_method)->not->toBeNull();
        } else {
            expect($refund->decided_by)->toBeNull();
        }
    }
});
