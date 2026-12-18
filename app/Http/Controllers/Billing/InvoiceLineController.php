<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\InvoiceLineRequest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\Billing\InvoiceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Hand-entered `other` lines and line removal on a draft. */
class InvoiceLineController extends Controller
{
    public function __construct(private readonly InvoiceService $invoices) {}

    public function store(InvoiceLineRequest $request, Invoice $invoice): RedirectResponse
    {
        $this->invoices->addOtherLine(
            $request->user(),
            $invoice,
            (string) $request->validated('description'),
            (int) $request->validated('quantity'),
            $request->unitPricePaise(),
        );

        return back()->with('status', 'Line added.');
    }

    public function destroy(Request $request, Invoice $invoice, InvoiceItem $item): RedirectResponse
    {
        $this->invoices->removeLine($request->user(), $invoice, $item);

        return back()->with('status', 'Line removed.');
    }
}
