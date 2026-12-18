<?php

namespace App\Services\Billing;

use App\Enums\ConsultationStatus;
use App\Enums\FeeStatus;
use App\Enums\InvoiceStatus;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\User;
use App\Services\Opd\OpdClock;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read models for the billing-core pages. Everything goes through the branch-scoped
 * models; money stays integer paise (the UI formats it with money.ts).
 */
class InvoicePages
{
    public const STATUSES = ['draft', 'issued', 'cancelled'];

    public function __construct(
        private readonly InvoiceBuilder $builder,
        private readonly OpdClock $clock,
    ) {}

    /** Invoice list: search by invoice number or UHID, filter by status. */
    public function index(?string $q, ?string $status): LengthAwarePaginator
    {
        $q = trim((string) $q);
        $query = Invoice::query()->with('patient:id,uhid,name')->orderByDesc('id');
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $query->where('status', $status);
        }
        if ($q !== '') {
            $like = '%'.addcslashes(mb_strtoupper($q), '\\%_').'%';
            $query->where(fn (Builder $w) => $w->where('invoice_no', 'like', $like)
                ->orWhereHas('patient', fn (Builder $p) => $p->where('uhid', 'like', $like)));
        }
        $page = $query->paginate(25)->withQueryString();
        $totals = InvoiceTotals::forInvoices($page->items());

        return $page->through(fn (Invoice $invoice) => [
            'id' => $invoice->id,
            'invoice_no' => $invoice->invoice_no,
            'status' => $invoice->status->value,
            'date' => ($invoice->issued_at ?? $invoice->created_at)?->toIso8601String(),
            'uhid' => $invoice->patient?->uhid,
            'patient' => $invoice->patient?->name,
            'total_paise' => (int) $invoice->total_paise,
            'balance_paise' => $invoice->status === InvoiceStatus::Issued ? $totals[$invoice->id]->balance() : null,
        ]);
    }

    /**
     * Encounters to bill: by UHID or token ("T-07" / "7", today's tokens). Without a search, the last
     * week's encounters with the fee still pending. Billable first: a signed consultation with the fee pending.
     *
     * @return list<array<string, mixed>>
     */
    public function encounters(?string $q): array
    {
        $q = trim((string) $q);
        $query = Encounter::query()->with(['patient:id,uhid,name,gender,dob,age_years_approx', 'doctor:id,name', 'consultation:id,encounter_id,status'])
            ->orderByDesc('checked_in_at')->orderByDesc('id')->limit(50);

        if (preg_match('/^(?:t-?)?(\d{1,4})\z/i', $q, $m) === 1) {
            $query->where('token_date', $this->clock->storedDate($this->clock->today()))->where('token_no', (int) $m[1]);
        } elseif ($q !== '') {
            $like = addcslashes(mb_strtoupper($q), '\\%_').'%';
            $query->whereHas('patient', fn (Builder $p) => $p->where('uhid', 'like', $like));
        } else {
            $query->where('fee_status', FeeStatus::Pending->value)
                ->where('checked_in_at', '>=', $this->clock->now()->subDays(7)->utc());
        }

        $encounters = $query->get();
        $drafts = Invoice::query()->whereIn('encounter_id', $encounters->pluck('id'))->where('status', InvoiceStatus::Draft->value)
            ->pluck('id', 'encounter_id');

        return $encounters->map(function (Encounter $e) use ($drafts) {
            $signed = $e->consultation?->status === ConsultationStatus::Signed;

            return [
                'id' => $e->id,
                'token' => 'T-'.str_pad((string) $e->token_no, 2, '0', STR_PAD_LEFT),
                'date' => $e->token_date?->toDateString(),
                'uhid' => $e->patient?->uhid,
                'patient' => $e->patient?->name,
                'doctor' => $e->doctor?->name,
                'status' => $e->status->value,
                'consultation_signed' => $signed,
                'fee_status' => $e->fee_status->value,
                'billable' => $signed && $e->fee_status === FeeStatus::Pending,
                'draft_invoice_id' => $drafts[$e->id] ?? null,
            ];
        })->sortBy(fn (array $row) => $row['billable'] ? 0 : 1)->values()->all();
    }

    /** Everything InvoiceEdit and InvoiceShow need. */
    public function invoice(Invoice $invoice, User $user): array
    {
        $invoice->loadMissing(['patient:id,uhid,name,gender,dob,age_years_approx', 'encounter', 'encounter.doctor:id,name', 'items', 'payments.receiver:id,name', 'creator:id,name', 'issuer:id,name']);
        $isDraft = $invoice->status === InvoiceStatus::Draft;
        $patient = $invoice->patient;

        return [
            'invoice' => [
                'id' => $invoice->id,
                'invoice_no' => $invoice->invoice_no,
                'status' => $invoice->status->value,
                'created_at' => $invoice->created_at?->toIso8601String(),
                'created_by' => $invoice->creator?->name,
                'issued_at' => $invoice->issued_at?->toIso8601String(),
                'issued_by' => $invoice->issuer?->name,
                'cancelled_at' => $invoice->cancelled_at?->toIso8601String(),
                'cancel_reason' => $invoice->cancel_reason,
                'discount_reason' => $invoice->discount_reason,
                ...InvoiceTotals::for($invoice)->toArray(),
            ],
            'patient' => [
                'id' => $patient?->id,
                'uhid' => $patient?->uhid,
                'name' => $patient?->name,
                'sex' => $patient?->gender?->value,
                'age' => $patient?->dob?->age ?? $patient?->age_years_approx,
            ],
            'encounter' => $invoice->encounter ? [
                'id' => $invoice->encounter->id,
                'token' => 'T-'.str_pad((string) $invoice->encounter->token_no, 2, '0', STR_PAD_LEFT),
                'date' => $invoice->encounter->token_date?->toDateString(),
                'doctor' => $invoice->encounter->doctor?->name,
            ] : null,
            'items' => $invoice->items->map(fn (InvoiceItem $item) => [
                'id' => $item->id,
                'kind' => $item->kind->value,
                'description' => $item->description,
                'source_type' => $item->source_type,
                'quantity' => (int) $item->quantity,
                'unit_price_paise' => (int) $item->unit_price_paise,
                'amount_paise' => (int) $item->amount_paise,
            ])->values()->all(),
            'payments' => $invoice->payments->map(fn (Payment $p) => [
                'id' => $p->id,
                'receipt_no' => $p->receipt_no,
                'amount_paise' => (int) $p->amount_paise,
                'method' => $p->method->value,
                'reference' => $p->reference,
                'received_at' => $p->received_at?->toIso8601String(),
                'received_by' => $p->receiver?->name,
            ])->values()->all(),
            // Proposed lines are only offered on a draft linked to a visit.
            'candidates' => $isDraft && $invoice->encounter ? $this->builder->candidates($invoice->encounter) : [],
            'can' => [
                'edit' => $isDraft && $user->can('update', $invoice),
                'issue' => $isDraft && $user->can('update', $invoice),
                'cancel' => $invoice->status !== InvoiceStatus::Cancelled && $invoice->payments->isEmpty() && $user->can('update', $invoice),
                'pay' => $invoice->status === InvoiceStatus::Issued && $user->can('pay', $invoice),
            ],
        ];
    }

    /** Data for the printable invoice and receipt (hospital name, branch, synthetic patient identifiers). */
    public function printHeader(int $branchId): array
    {
        $branch = Branch::query()->find($branchId);

        return ['hospital' => (string) config('app.name'), 'branch' => $branch?->name, 'branch_code' => $branch?->code];
    }
}
