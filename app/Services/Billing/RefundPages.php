<?php

namespace App\Services\Billing;

use App\Enums\RefundStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Policies\RefundPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;

/**
 * Read side for the refunds screens. Branch scoping comes from the models'
 * global scope. Patient details are limited to UHID and name.
 *
 * Visibility: a user with `billing.refunds.approve` sees every refund in their
 * branches; a requester without it sees only the refunds they requested.
 * The `can_*` flags are UI hints; the server re-checks every action.
 */
class RefundPages
{
    public const STATUSES = ['requested', 'approved', 'rejected', 'all'];

    public const LIST_LIMIT = 200;

    /** @return array<string, mixed> */
    public function index(User $user, string $status): array
    {
        $status = in_array($status, self::STATUSES, true) ? $status : 'requested';
        $seesAll = $user->hasPermission('billing.refunds.approve');

        $base = fn (): Builder => Refund::query()
            ->when(! $seesAll, fn (Builder $q) => $q->where('requested_by', $user->id));

        $counts = $base()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $refunds = $base()
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->with(['invoice:id,invoice_no,patient_id,total_paise', 'invoice.patient:id,uhid,name', 'payment:id,receipt_no,amount_paise', 'requester:id,name', 'decider:id,name'])
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return [
            'status' => $status,
            'sees_all' => $seesAll,
            'can_approve' => $seesAll,
            'counts' => [
                'requested' => (int) ($counts[RefundStatus::Requested->value] ?? 0),
                'approved' => (int) ($counts[RefundStatus::Approved->value] ?? 0),
                'rejected' => (int) ($counts[RefundStatus::Rejected->value] ?? 0),
            ],
            'refunds' => $refunds->map(fn (Refund $r) => [
                ...$this->refundRow($r, $user),
                'invoice' => [
                    'id' => (string) $r->invoice_id,
                    'invoice_no' => $r->invoice?->invoice_no,
                    'total_paise' => (int) $r->invoice?->total_paise,
                    'show_url' => self::invoiceUrl((int) $r->invoice_id),
                ],
                'patient' => ['uhid' => $r->invoice?->patient?->uhid, 'name' => $r->invoice?->patient?->name],
                'payment' => [
                    'id' => (string) $r->payment_id,
                    'receipt_no' => $r->payment?->receipt_no,
                    'amount_paise' => (int) $r->payment?->amount_paise,
                ],
            ])->values()->all(),
            'limit' => self::LIST_LIMIT,
        ];
    }

    /** JSON for RefundPanel on the invoice page. @return array<string, mixed> */
    public function forInvoice(Invoice $invoice, User $user): array
    {
        $payments = Payment::query()->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $amounts = RefundAmounts::forPayments($payments);
        $acceptsRefunds = RefundPolicy::invoiceAcceptsRefunds($invoice);

        $refunds = Refund::query()
            ->where('invoice_id', $invoice->id)
            ->with(['payment:id,receipt_no', 'requester:id,name', 'decider:id,name'])
            ->orderBy('id')
            ->get();

        return [
            'invoice' => [
                'id' => (string) $invoice->id,
                'invoice_no' => $invoice->invoice_no,
                'status' => $invoice->status->value,
                'accepts_refunds' => $acceptsRefunds,
            ],
            'payments' => $payments->map(fn (Payment $p) => [
                'id' => (string) $p->id,
                'receipt_no' => $p->receipt_no,
                'amount_paise' => (int) $p->amount_paise,
                'method' => $p->method->value,
                'received_at' => $p->received_at->toIso8601String(),
                'approved_refunds_paise' => $amounts[$p->id]['approved'],
                'requested_refunds_paise' => $amounts[$p->id]['requested'],
                'refundable_paise' => $amounts[$p->id]['refundable'],
                'can_request' => $acceptsRefunds && $user->can('request', [Refund::class, $p]) && $amounts[$p->id]['refundable'] > 0,
                'request_url' => route('billing.refunds.store', $p, absolute: false),
            ])->values()->all(),
            'refunds' => $refunds->map(fn (Refund $r) => [
                ...$this->refundRow($r, $user),
                'payment' => ['id' => (string) $r->payment_id, 'receipt_no' => $r->payment?->receipt_no],
            ])->values()->all(),
        ];
    }

    /** Link to billing-core's invoice page, once that route exists (null until then). */
    public static function invoiceUrl(int $invoiceId): ?string
    {
        return Route::has('billing.invoices.show') ? route('billing.invoices.show', $invoiceId, absolute: false) : null;
    }

    /** @return array<string, mixed> */
    private function refundRow(Refund $r, User $user): array
    {
        $canDecide = RefundService::canDecide($user, $r);

        return [
            'id' => (string) $r->id,
            'amount_paise' => (int) $r->amount_paise,
            'reason' => $r->reason,
            'status' => $r->status->value,
            'requested_by' => $r->requester?->name,
            'requested_by_me' => (int) $r->requested_by === (int) $user->id,
            'requested_at' => $r->requested_at->toIso8601String(),
            'decided_by' => $r->decider?->name,
            'decided_at' => $r->decided_at?->toIso8601String(),
            'decision_note' => $r->decision_note,
            'refund_method' => $r->refund_method,
            'can_decide' => $canDecide,
            'approve_url' => $canDecide ? route('billing.refunds.approve', $r, absolute: false) : null,
            'reject_url' => $canDecide ? route('billing.refunds.reject', $r, absolute: false) : null,
        ];
    }
}
