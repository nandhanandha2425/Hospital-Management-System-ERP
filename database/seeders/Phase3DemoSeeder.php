<?php

namespace Database\Seeders;

use App\Enums\FeeStatus;
use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PrescriptionStatus;
use App\Enums\RefundStatus;
use App\Enums\ServicePriceKind;
use App\Enums\StockMovementType;
use App\Models\Branch;
use App\Models\Dispensing;
use App\Models\DispensingItem;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\InvoiceCounter;
use App\Models\InvoiceItem;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\MedicineBatch;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\Refund;
use App\Models\ServicePrice;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\DemoRoster;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * SYNTHETIC demo data for Phase 3: two dispensings (one partial, one full) on
 * the Phase 2 demo prescriptions, and seven invoices (draft, issued unpaid,
 * partly paid, fully paid, refund awaiting approval, approved refund, plus the
 * supporting payments). Stock and ledger rows are changed consistently, FEFO.
 *
 * Refuses to run in production. Skips with a message when the Phase 1/2 demo
 * data or demo staff are missing, and does nothing when demo invoices exist.
 * Models only: no Phase 3 service is called, so no audit rows are written.
 * Refunds are requested by `billing@` and approved by `admin@`, never by the same user.
 *
 * Run: php artisan db:seed --class=Phase3DemoSeeder
 */
class Phase3DemoSeeder extends Seeder
{
    /** @var array<string, int> */
    private array $counts = ['dispensings' => 0, 'invoices' => 0, 'payments' => 0, 'refunds' => 0];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Phase3DemoSeeder refuses to run when APP_ENV=production.');
        }

        $this->call([PriceListSeeder::class, PharmacyStockSeeder::class]);

        $branch = Branch::query()->where('code', 'BR1')->firstOrFail();
        $demoPatient = fn ($q) => $q->withoutGlobalScopes()->whereBetween('mobile', [DemoRoster::MOBILE_MIN, DemoRoster::MOBILE_MAX]);

        if (Invoice::acrossBranches()->where('branch_id', $branch->id)->whereHas('patient', $demoPatient)->exists()) {
            $this->command?->info('Phase 3 demo invoices already exist; nothing to do.');

            return;
        }

        $pharmacist = User::query()->where('email', PharmacyStockSeeder::PHARMACIST_EMAIL)->first();
        $billing = User::query()->where('email', 'billing@example.test')->first();
        $admin = User::query()->where('email', 'admin@example.test')->first();

        $prescriptions = Prescription::acrossBranches()
            ->where('branch_id', $branch->id)
            ->where('status', PrescriptionStatus::Active)
            ->where('advice', 'like', Phase2DemoSeeder::MARKER.'%')
            ->with('items')
            ->orderBy('id')
            ->limit(2)
            ->get();
        $encounters = Encounter::acrossBranches()
            ->whereIn('id', LabOrder::acrossBranches()->where('clinical_note', 'like', Phase2DemoSeeder::MARKER.'%')->pluck('encounter_id'))
            ->orderBy('id')
            ->get()
            ->values();

        if ($pharmacist === null || $billing === null || $admin === null || $prescriptions->count() < 2 || $encounters->count() < 5) {
            $this->command?->warn('Phase 3 demo skipped: run DemoUsersSeeder, Phase1DemoSeeder and Phase2DemoSeeder first (needs demo pharmacy/billing/admin users, 2 active demo prescriptions and 5 demo encounters).');

            return;
        }

        DB::transaction(function () use ($branch, $prescriptions, $encounters, $pharmacist, $billing, $admin) {
            // Prescription 0: everything dispensed. Prescription 1: only part of the first medicine, so it stays partial.
            $full = $this->dispense($branch, $prescriptions[0], $pharmacist, null);
            $partial = $this->dispense($branch, $prescriptions[1], $pharmacist, 6);

            $this->invoices($branch, $encounters->all(), [$full, $partial], $billing, $admin);
        });

        $this->command?->info('Phase 3 demo data seeded: '.json_encode($this->counts));
    }

    /**
     * Dispense a prescription FEFO. With $firstLineLimit, only that many units of
     * the first line are dispensed and the other lines are left for later.
     *
     * @return list<DispensingItem>
     */
    private function dispense(Branch $branch, Prescription $prescription, User $pharmacist, ?int $firstLineLimit): array
    {
        $dispensing = Dispensing::query()->create([
            'branch_id' => $branch->id,
            'prescription_id' => $prescription->id,
            'patient_id' => $prescription->patient_id,
            'encounter_id' => $prescription->encounter_id,
            'dispensed_by' => $pharmacist->id,
            'dispensed_at' => now(),
            'note' => 'Synthetic demo dispensing',
        ]);
        $this->counts['dispensings']++;

        $items = [];

        foreach ($prescription->items->sortBy('position')->values() as $index => $line) {
            if ($firstLineLimit !== null && $index > 0) {
                break;
            }

            $needed = $this->prescribedQuantity($line->frequency, (int) $line->duration_days);
            $needed = $firstLineLimit !== null ? min($needed, $firstLineLimit) : $needed;

            $batches = MedicineBatch::acrossBranches()
                ->where('branch_id', $branch->id)
                ->where('medicine_id', $line->medicine_id)
                ->where('is_active', true)
                ->whereDate('expiry_date', '>', now()->toDateString())
                ->where('quantity_on_hand', '>', 0)
                ->orderBy('expiry_date')->orderBy('id')
                ->get();

            foreach ($batches as $batch) {
                if ($needed <= 0) {
                    break;
                }

                $take = min($needed, $batch->quantity_on_hand);
                $batch->quantity_on_hand -= $take;
                $batch->save();

                StockMovement::query()->create([
                    'branch_id' => $branch->id,
                    'medicine_batch_id' => $batch->id,
                    'type' => StockMovementType::Dispense,
                    'quantity' => -$take,
                    'balance_after' => $batch->quantity_on_hand,
                    'reason' => null,
                    'reference_type' => 'dispensing',
                    'reference_id' => $dispensing->id,
                    'user_id' => $pharmacist->id,
                    'occurred_at' => now(),
                ]);

                $items[] = DispensingItem::query()->create([
                    'branch_id' => $branch->id,
                    'dispensing_id' => $dispensing->id,
                    'prescription_item_id' => $line->id,
                    'medicine_id' => $line->medicine_id,
                    'medicine_batch_id' => $batch->id,
                    'quantity' => $take,
                    'unit_price_paise' => $batch->unit_price_paise,
                    'line_total_paise' => $take * $batch->unit_price_paise,
                ]);
                $needed -= $take;
            }

            if ($needed > 0) {
                throw new RuntimeException('Phase 3 demo needs more stock for '.$line->medicine_name.'; run PharmacyStockSeeder.');
            }
        }

        return $items;
    }

    /** "1-0-1" x days. The demo prescriptions only use that dose pattern. */
    private function prescribedQuantity(string $frequency, int $days): int
    {
        return (int) array_sum(array_map('intval', explode('-', $frequency))) * $days;
    }

    /**
     * @param  list<Encounter>  $encounters
     * @param  list<list<DispensingItem>>  $dispensed
     */
    private function invoices(Branch $branch, array $encounters, array $dispensed, User $billing, User $admin): void
    {
        // 1 draft: consultation + the fully dispensed medicines.
        $this->invoice($branch, $encounters[0], InvoiceStatus::Draft, $billing, [
            $this->consultationLine($branch, $encounters[0]),
            ...$this->pharmacyLines($dispensed[0]),
        ]);

        // 2 issued, unpaid: consultation + the partly dispensed medicine.
        $this->invoice($branch, $encounters[1], InvoiceStatus::Issued, $billing, [
            $this->consultationLine($branch, $encounters[1]),
            ...$this->pharmacyLines($dispensed[1]),
        ]);

        // 3 issued, partly paid.
        $partlyPaid = $this->invoice($branch, $encounters[2], InvoiceStatus::Issued, $billing, [
            $this->consultationLine($branch, $encounters[2]),
            ...$this->labLines($branch, $encounters[2]),
        ]);
        $this->pay($partlyPaid, 20000, PaymentMethod::Cash, null, $billing);

        // 4 issued, fully paid with a discount, over two payments.
        $paid = $this->invoice($branch, $encounters[3], InvoiceStatus::Issued, $billing, [
            $this->consultationLine($branch, $encounters[3]),
            ...$this->labLines($branch, $encounters[3]),
        ], 5000, 'Synthetic demo: staff family discount');
        $this->pay($paid, 10000, PaymentMethod::Cash, null, $billing);
        $this->pay($paid, $paid->total_paise - 10000, PaymentMethod::Upi, 'SYNUPI0001', $billing);
        Encounter::acrossBranches()->whereKey($encounters[3]->id)->update(['fee_status' => FeeStatus::Paid]);

        // 5 paid in full, with a refund waiting for approval; 6 paid in full, refund approved by someone else.
        foreach ([RefundStatus::Requested, RefundStatus::Approved] as $status) {
            $invoice = $this->invoice($branch, $encounters[4], InvoiceStatus::Issued, $billing, [
                ['kind' => InvoiceItemKind::Other, 'description' => 'Dressing and minor procedure', 'source_type' => null, 'source_id' => null, 'quantity' => 1, 'unit_price_paise' => 25000],
            ]);
            $payment = $this->pay($invoice, 25000, PaymentMethod::Card, 'SYNCARD'.$status->value, $billing);
            $approved = $status === RefundStatus::Approved;

            Refund::query()->create([
                'branch_id' => $branch->id,
                'invoice_id' => $invoice->id,
                'payment_id' => $payment->id,
                'amount_paise' => $approved ? 5000 : 10000,
                'reason' => $approved ? 'Synthetic demo: procedure not performed' : 'Synthetic demo: charged twice by mistake',
                'status' => $status,
                'requested_by' => $billing->id,
                'requested_at' => now()->subHour(),
                'decided_by' => $approved ? $admin->id : null,
                'decided_at' => $approved ? now() : null,
                'decision_note' => $approved ? 'Synthetic demo: approved' : null,
                'refund_method' => $approved ? PaymentMethod::Card->value : null,
            ]);
            $this->counts['refunds']++;
        }
    }

    /**
     * @param  list<array{kind: InvoiceItemKind, description: string, source_type: ?string, source_id: ?int, quantity: int, unit_price_paise: int}>  $lines
     */
    private function invoice(Branch $branch, Encounter $encounter, InvoiceStatus $status, User $billing, array $lines, int $discount = 0, ?string $discountReason = null): Invoice
    {
        $subtotal = array_sum(array_map(fn ($l) => $l['quantity'] * $l['unit_price_paise'], $lines));
        $issued = $status === InvoiceStatus::Issued;
        $issuedAt = CarbonImmutable::now(config('app.timezone') ?: 'UTC');

        $invoice = Invoice::query()->create([
            'branch_id' => $branch->id,
            'patient_id' => $encounter->patient_id,
            'encounter_id' => $encounter->id,
            'invoice_no' => $issued ? $this->nextNumber($branch, 'INV', $issuedAt) : null,
            'status' => $status,
            'subtotal_paise' => $subtotal,
            'discount_paise' => $discount,
            'total_paise' => $subtotal - $discount,
            'discount_reason' => $discount > 0 ? $discountReason : null,
            'created_by' => $billing->id,
            'issued_at' => $issued ? $issuedAt : null,
            'issued_by' => $issued ? $billing->id : null,
        ]);

        foreach ($lines as $line) {
            InvoiceItem::query()->create($line + [
                'branch_id' => $branch->id,
                'invoice_id' => $invoice->id,
                'amount_paise' => $line['quantity'] * $line['unit_price_paise'],
            ]);
        }

        $this->counts['invoices']++;

        return $invoice;
    }

    private function pay(Invoice $invoice, int $amount, PaymentMethod $method, ?string $reference, User $billing): Payment
    {
        $this->counts['payments']++;

        return Payment::query()->create([
            'branch_id' => $invoice->branch_id,
            'invoice_id' => $invoice->id,
            'receipt_no' => $this->nextNumber(Branch::query()->findOrFail($invoice->branch_id), 'RCT', CarbonImmutable::now(config('app.timezone') ?: 'UTC')),
            'amount_paise' => $amount,
            'method' => $method,
            'reference' => $reference,
            'received_by' => $billing->id,
            'received_at' => now(),
        ]);
    }

    /** INV|RCT/{Indian FY start year}/{6-digit running number}; April starts a new year. */
    private function nextNumber(Branch $branch, string $series, CarbonImmutable $at): string
    {
        $fiscalYear = $at->month >= 4 ? $at->year : $at->year - 1;
        $counter = InvoiceCounter::query()->firstOrCreate(
            ['branch_id' => $branch->id, 'series' => $series, 'fiscal_year' => $fiscalYear],
            ['last_no' => 0],
        );
        $counter->update(['last_no' => $counter->last_no + 1]);

        return sprintf('%s/%d/%06d', $series, $fiscalYear, $counter->last_no);
    }

    /** @return array{kind: InvoiceItemKind, description: string, source_type: string, source_id: int, quantity: int, unit_price_paise: int} */
    private function consultationLine(Branch $branch, Encounter $encounter): array
    {
        $prices = ServicePrice::acrossBranches()->where(['branch_id' => $branch->id, 'kind' => ServicePriceKind::Consultation->value])
            ->where(fn ($q) => $q->where('ref_id', $encounter->doctor_id)->orWhereNull('ref_id'))
            ->orderByRaw('ref_id is null')->first();

        return [
            'kind' => InvoiceItemKind::Consultation,
            'description' => 'Consultation',
            'source_type' => 'encounter',
            'source_id' => $encounter->id,
            'quantity' => 1,
            'unit_price_paise' => $prices->price_paise ?? PriceListSeeder::DEFAULT_CONSULTATION_PAISE,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function labLines(Branch $branch, Encounter $encounter): array
    {
        $lines = [];

        foreach (LabOrderItem::acrossBranches()->whereIn('lab_order_id', LabOrder::acrossBranches()->where('encounter_id', $encounter->id)->pluck('id'))->orderBy('id')->get() as $item) {
            $price = ServicePrice::acrossBranches()->where(['branch_id' => $branch->id, 'kind' => ServicePriceKind::LabTest->value, 'ref_id' => $item->lab_test_id])->value('price_paise');
            $lines[] = [
                'kind' => InvoiceItemKind::Lab,
                'description' => $item->test_name,
                'source_type' => 'lab_order_item',
                'source_id' => $item->id,
                'quantity' => 1,
                'unit_price_paise' => (int) $price,
            ];
        }

        return $lines;
    }

    /**
     * @param  list<DispensingItem>  $items
     * @return list<array<string, mixed>>
     */
    private function pharmacyLines(array $items): array
    {
        return array_map(function (DispensingItem $item) {
            $medicine = $item->medicine()->withoutGlobalScopes()->first();

            return [
                'kind' => InvoiceItemKind::Pharmacy,
                'description' => trim(($medicine?->name ?? 'Medicine').' '.($medicine?->strength ?? '')),
                'source_type' => 'dispensing_item',
                'source_id' => $item->id,
                'quantity' => $item->quantity,
                'unit_price_paise' => $item->unit_price_paise,
            ];
        }, $items);
    }
}
