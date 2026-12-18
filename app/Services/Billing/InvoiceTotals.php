<?php

namespace App\Services\Billing;

use App\Enums\RefundStatus;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

/**
 * The one place invoice money is derived (docs/phase3-contract.md, Money):
 *
 *   paid     = sum(payments)
 *   refunded = sum(refunds where status = approved)   (requested and rejected never count)
 *   net_paid = paid - refunded
 *   balance  = total - net_paid
 *
 * Nothing here is stored. All values are integer paise. The refunds workstream
 * calls InvoiceTotals::for() / ::forInvoices() too.
 */
final class InvoiceTotals
{
    public function __construct(
        public readonly int $subtotal,
        public readonly int $discount,
        public readonly int $total,
        public readonly int $paid,
        public readonly int $refunded,
    ) {}

    /** Totals for one invoice, read from the database (call inside the transaction that holds the invoice lock when deciding). */
    public static function for(Invoice $invoice): self
    {
        return self::forInvoices([$invoice])[$invoice->id];
    }

    /**
     * Totals for many invoices with two grouped queries (list pages, reports).
     *
     * @param  iterable<Invoice>  $invoices
     * @return array<int, self> keyed by invoice id
     */
    public static function forInvoices(iterable $invoices): array
    {
        $byId = [];
        foreach ($invoices as $invoice) {
            $byId[$invoice->id] = $invoice;
        }
        if ($byId === []) {
            return [];
        }
        $ids = array_keys($byId);
        // Raw tables on purpose: the invoices were already loaded through the branch scope, and payments/refunds share their branch.
        $paid = DB::table('payments')->whereIn('invoice_id', $ids)->groupBy('invoice_id')
            ->selectRaw('invoice_id, sum(amount_paise) as total')->pluck('total', 'invoice_id');
        $refunded = DB::table('refunds')->whereIn('invoice_id', $ids)->where('status', RefundStatus::Approved->value)->groupBy('invoice_id')
            ->selectRaw('invoice_id, sum(amount_paise) as total')->pluck('total', 'invoice_id');

        $result = [];
        foreach ($byId as $id => $invoice) {
            $result[$id] = new self(
                (int) $invoice->subtotal_paise,
                (int) $invoice->discount_paise,
                (int) $invoice->total_paise,
                (int) ($paid[$id] ?? 0),
                (int) ($refunded[$id] ?? 0),
            );
        }

        return $result;
    }

    /**
     * Pure derivation for given amounts (used by tests and anyone holding rows in memory).
     *
     * @param  iterable<int>  $payments  payment amounts in paise
     * @param  iterable<array{amount: int, status: RefundStatus|string}>  $refunds
     */
    public static function fromAmounts(int $total, iterable $payments, iterable $refunds = [], int $subtotal = 0, int $discount = 0): self
    {
        $paid = 0;
        foreach ($payments as $amount) {
            $paid += (int) $amount;
        }
        $refunded = 0;
        foreach ($refunds as $refund) {
            $status = $refund['status'] instanceof RefundStatus ? $refund['status'] : RefundStatus::from($refund['status']);
            if ($status === RefundStatus::Approved) {
                $refunded += (int) $refund['amount'];
            }
        }

        return new self($subtotal ?: $total, $discount, $total, $paid, $refunded);
    }

    public function netPaid(): int
    {
        return $this->paid - $this->refunded;
    }

    public function balance(): int
    {
        return $this->total - $this->netPaid();
    }

    public function isFullyPaid(): bool
    {
        return $this->total > 0 && $this->balance() <= 0;
    }

    /** @return array{subtotal_paise: int, discount_paise: int, total_paise: int, paid_paise: int, refunded_paise: int, net_paid_paise: int, balance_paise: int} */
    public function toArray(): array
    {
        return [
            'subtotal_paise' => $this->subtotal,
            'discount_paise' => $this->discount,
            'total_paise' => $this->total,
            'paid_paise' => $this->paid,
            'refunded_paise' => $this->refunded,
            'net_paid_paise' => $this->netPaid(),
            'balance_paise' => $this->balance(),
        ];
    }
}
