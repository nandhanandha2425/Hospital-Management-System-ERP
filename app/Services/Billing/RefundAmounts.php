<?php

namespace App\Services\Billing;

use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Refund;

/**
 * Refund arithmetic per payment, in integer paise (docs/refunds.md).
 *
 *   refundable = payment amount - (approved refunds + still-requested refunds)
 *
 * A requested refund RESERVES its amount, so two open requests can never add
 * up to more than the payment. Rejected refunds release it. Call
 * `forPayment()` inside the transaction after locking the payment row when
 * the answer decides a write (RefundService::request does).
 *
 * The invoice-level totals (paid, refunded, net paid, balance) belong to
 * billing-core's InvoiceTotals; this class only answers "how much of THIS
 * payment can still be refunded".
 */
final class RefundAmounts
{
    /** @return array{approved: int, requested: int, refundable: int} */
    public static function forPayment(Payment $payment): array
    {
        return self::forPayments([$payment])[(int) $payment->getKey()];
    }

    /**
     * Batched for lists (one query for all payments).
     *
     * @param  iterable<Payment>  $payments
     * @return array<int, array{approved: int, requested: int, refundable: int}>
     */
    public static function forPayments(iterable $payments): array
    {
        $amounts = [];
        foreach ($payments as $payment) {
            $amounts[(int) $payment->getKey()] = (int) $payment->amount_paise;
        }

        if ($amounts === []) {
            return [];
        }

        // Unscoped on purpose: the caller already holds payments it may see,
        // and a refund always lives in its payment's branch.
        $sums = Refund::acrossBranches()
            ->toBase()
            ->whereIn('payment_id', array_keys($amounts))
            ->whereIn('status', [RefundStatus::Approved->value, RefundStatus::Requested->value])
            ->selectRaw('payment_id, status, SUM(amount_paise) as total')
            ->groupBy('payment_id', 'status')
            ->get();

        $result = [];
        foreach ($amounts as $id => $amount) {
            $result[$id] = ['approved' => 0, 'requested' => 0, 'refundable' => $amount];
        }

        foreach ($sums as $row) {
            $id = (int) $row->payment_id;
            $result[$id][(string) $row->status === RefundStatus::Approved->value ? 'approved' : 'requested'] += (int) $row->total;
        }

        foreach ($result as $id => $row) {
            // Never negative, even if a raw write ever slipped past the service.
            $result[$id]['refundable'] = max(0, $amounts[$id] - $row['approved'] - $row['requested']);
        }

        return $result;
    }
}
