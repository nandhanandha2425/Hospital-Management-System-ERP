<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Billing\InvoicePages;
use App\Services\Billing\InvoiceTotals;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

/** Printable receipt of one payment. Viewing is audited (`billing.receipt.viewed`) by the route. */
class ReceiptController extends Controller
{
    public function show(Payment $payment, InvoicePages $pages): View
    {
        Gate::authorize('view', $payment);
        $payment->load(['invoice.patient:id,uhid,name', 'receiver:id,name']);

        return view('billing.receipt', [
            ...$pages->printHeader((int) $payment->branch_id),
            'payment' => $payment,
            'invoice' => $payment->invoice,
            'patient' => $payment->invoice->patient,
            'totals' => InvoiceTotals::for($payment->invoice),
        ]);
    }
}
