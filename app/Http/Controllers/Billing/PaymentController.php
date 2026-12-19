<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\PaymentStoreRequest;
use App\Models\Invoice;
use App\Services\Billing\PaymentService;
use Illuminate\Http\RedirectResponse;

/** Records a payment against an issued invoice (PaymentService locks the invoice and checks the balance). */
class PaymentController extends Controller
{
    public function store(PaymentStoreRequest $request, Invoice $invoice, PaymentService $payments): RedirectResponse
    {
        $payment = $payments->record(
            $request->user(),
            $invoice,
            $request->amountPaise(),
            $request->paymentMethod(),
            $request->validated('reference'),
            $request->validated('idempotency_key'),
        );

        return to_route('billing.invoices.show', $invoice)->with('status', "Payment recorded. Receipt {$payment->receipt_no}.");
    }
}
