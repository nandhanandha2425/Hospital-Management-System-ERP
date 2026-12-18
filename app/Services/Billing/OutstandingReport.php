<?php

namespace App\Services\Billing;

use App\Enums\InvoiceStatus;
use App\Enums\RefundStatus;
use App\Models\Invoice;
use App\Services\Opd\OpdClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Outstanding balances: issued invoices with balance > 0, grouped per patient,
 * with the age of each invoice in days (from the hospital-local issue date)
 * and the buckets 0-30, 31-60 and 61+ days.
 *
 * MONEY PARITY: the per-invoice figures below MUST equal billing-core's
 * `App\Services\Billing\InvoiceTotals` (docs/phase3-contract.md, Money):
 *
 *   paid     = sum(payments.amount_paise)
 *   refunded = sum(refunds.amount_paise where status = approved)
 *   net_paid = paid - refunded
 *   balance  = total_paise - net_paid
 *
 * They are computed here only because InvoiceTotals is built in parallel on
 * another branch. The integrator swaps these sums for InvoiceTotals and keeps
 * tests/Feature/Refunds/OutstandingReportTest.php as the parity test.
 *
 * Patient fields: UHID and name only (no phone, no address). Branch scoping
 * comes from the Invoice model's global scope.
 */
class OutstandingReport
{
    /** Cap on patients returned in one report; the page says when it is reached. */
    public const MAX_PATIENTS = 500;

    public function __construct(private readonly OpdClock $clock) {}

    /** @return array<string, mixed> */
    public function build(?string $uhid = null): array
    {
        // UHIDs are letters, digits and dashes: anything else (including LIKE wildcards) is dropped.
        $uhid = $uhid === null ? null : strtoupper((string) preg_replace('/[^A-Za-z0-9-]/', '', $uhid));

        $today = CarbonImmutable::parse($this->clock->today(), $this->clock->timezone())->startOfDay();

        $invoices = $this->query($uhid)->get();

        $buckets = ['0_30' => 0, '31_60' => 0, '61_plus' => 0];
        $patients = [];

        foreach ($invoices as $invoice) {
            $total = (int) $invoice->total_paise;
            $paid = (int) $invoice->getAttribute('paid_paise');
            $refunded = (int) $invoice->getAttribute('refunded_paise');
            $netPaid = $paid - $refunded;
            $balance = $total - $netPaid;

            if ($balance <= 0) {
                continue; // the SQL filter already excludes these; kept as a guard
            }

            $issuedDay = $invoice->issued_at
                ? CarbonImmutable::parse($invoice->issued_at->setTimezone($this->clock->timezone())->toDateString(), $this->clock->timezone())
                : $today;
            $age = max(0, (int) $issuedDay->diffInDays($today));
            $bucket = self::bucket($age);
            $buckets[$bucket] += $balance;

            $patientId = (int) $invoice->patient_id;
            $patients[$patientId] ??= [
                'patient' => ['id' => (string) $patientId, 'uhid' => $invoice->patient?->uhid, 'name' => $invoice->patient?->name],
                'balance_paise' => 0,
                'oldest_age_days' => 0,
                'buckets' => ['0_30' => 0, '31_60' => 0, '61_plus' => 0],
                'invoices' => [],
            ];

            $patients[$patientId]['balance_paise'] += $balance;
            $patients[$patientId]['oldest_age_days'] = max($patients[$patientId]['oldest_age_days'], $age);
            $patients[$patientId]['buckets'][$bucket] += $balance;
            $patients[$patientId]['invoices'][] = [
                'id' => (string) $invoice->id,
                'invoice_no' => $invoice->invoice_no,
                'issued_at' => $invoice->issued_at?->toIso8601String(),
                'age_days' => $age,
                'bucket' => $bucket,
                'total_paise' => $total,
                'paid_paise' => $paid,
                'refunded_paise' => $refunded,
                'net_paid_paise' => $netPaid,
                'balance_paise' => $balance,
            ];
        }

        $rows = array_values($patients);
        usort($rows, fn (array $a, array $b) => [$b['oldest_age_days'], $b['balance_paise']] <=> [$a['oldest_age_days'], $a['balance_paise']]);

        return [
            'as_of' => $this->clock->today(),
            'search' => $uhid,
            'totals' => [
                'patients' => count($rows),
                'invoices' => array_sum(array_map(fn (array $r) => count($r['invoices']), $rows)),
                'balance_paise' => array_sum($buckets),
                'buckets' => $buckets,
            ],
            'truncated' => count($rows) > self::MAX_PATIENTS,
            'patients' => array_slice($rows, 0, self::MAX_PATIENTS),
        ];
    }

    public static function bucket(int $ageDays): string
    {
        return match (true) {
            $ageDays <= 30 => '0_30',
            $ageDays <= 60 => '31_60',
            default => '61_plus',
        };
    }

    /**
     * Issued invoices whose balance is positive. The filter is written as
     * `total + refunded > paid` (additions only) so unsigned columns never go
     * negative on MySQL; it is the same condition as `balance > 0`.
     *
     * @return Builder<Invoice>
     */
    private function query(?string $uhid): Builder
    {
        $paid = DB::table('payments')
            ->selectRaw('COALESCE(SUM(payments.amount_paise), 0)')
            ->whereColumn('payments.invoice_id', 'invoices.id');

        $refunded = DB::table('refunds')
            ->selectRaw('COALESCE(SUM(refunds.amount_paise), 0)')
            ->whereColumn('refunds.invoice_id', 'invoices.id')
            ->where('refunds.status', RefundStatus::Approved->value);

        $query = Invoice::query()
            ->select(['invoices.id', 'invoices.branch_id', 'invoices.patient_id', 'invoices.invoice_no', 'invoices.total_paise', 'invoices.issued_at'])
            ->selectSub($paid, 'paid_paise')
            ->selectSub($refunded, 'refunded_paise')
            ->where('invoices.status', InvoiceStatus::Issued->value)
            ->whereRaw(
                '(invoices.total_paise + ('.$refunded->toSql().')) > ('.$paid->toSql().')',
                [...$refunded->getBindings(), ...$paid->getBindings()],
            )
            ->with('patient:id,uhid,name')
            ->orderBy('invoices.issued_at')
            ->orderBy('invoices.id');

        if ($uhid !== null && $uhid !== '') {
            $query->whereHas('patient', fn (Builder $q) => $q->where('uhid', 'like', '%'.$uhid.'%'));
        }

        return $query;
    }
}
