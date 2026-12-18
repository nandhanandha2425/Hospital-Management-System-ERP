<?php

namespace App\Http\Controllers\Billing;

use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\FeeWaiveRequest;
use App\Http\Requests\Billing\InvoiceCancelRequest;
use App\Http\Requests\Billing\InvoiceDiscountRequest;
use App\Http\Requests\Billing\InvoiceSourcesRequest;
use App\Http\Requests\Billing\InvoiceStoreRequest;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Services\Billing\FeeWaiverService;
use App\Services\Billing\InvoicePages;
use App\Services\Billing\InvoiceService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Invoices (docs/billing.md): list, open a draft for an encounter, edit the draft,
 * issue, cancel, view and print. Routes carry `can:`; the InvoicePolicy adds the
 * branch; InvoiceService re-checks state on locked rows.
 */
class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly InvoicePages $pages,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Invoice::class);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'in:'.implode(',', InvoicePages::STATUSES)],
        ]);

        return Inertia::render('hms/billing/InvoiceList', [
            'invoices' => $this->pages->index($data['q'] ?? null, $data['status'] ?? null),
            'filters' => ['q' => $data['q'] ?? '', 'status' => $data['status'] ?? ''],
            'can' => ['create' => $request->user()->can('create', Invoice::class)],
        ]);
    }

    /** Pick the encounter to bill (search by UHID or token). */
    public function createForEncounter(Request $request): Response
    {
        Gate::authorize('create', Invoice::class);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:40']])['q'] ?? '';

        return Inertia::render('hms/billing/NewInvoice', [
            'encounters' => $this->pages->encounters($q),
            'filters' => ['q' => $q],
            'can' => ['waive' => $request->user()->can('billing.invoices.edit')],
            'notice' => $request->session()->get('status'),
        ]);
    }

    public function store(InvoiceStoreRequest $request): RedirectResponse
    {
        $encounter = Encounter::query()->findOrFail((int) $request->validated('encounter_id'));
        $invoice = $this->invoices->createForEncounter($request->user(), $encounter, $request->sourceKeys());

        return to_route('billing.invoices.edit', $invoice)->with('status', 'Draft invoice ready. Check the lines, then issue it.');
    }

    public function edit(Request $request, Invoice $invoice): Response|RedirectResponse
    {
        Gate::authorize('view', $invoice);
        if ($invoice->status !== InvoiceStatus::Draft || ! $request->user()->can('update', $invoice)) {
            return to_route('billing.invoices.show', $invoice);
        }

        return Inertia::render('hms/billing/InvoiceEdit', [
            ...$this->pages->invoice($invoice, $request->user()),
            'notice' => $request->session()->get('status'),
        ]);
    }

    /** Adds proposed (not yet billed) lines of the encounter to the draft. */
    public function update(InvoiceSourcesRequest $request, Invoice $invoice): RedirectResponse
    {
        $this->invoices->addSources($request->user(), $invoice, $request->sourceKeys());

        return back()->with('status', 'Lines added.');
    }

    public function discount(InvoiceDiscountRequest $request, Invoice $invoice): RedirectResponse
    {
        $this->invoices->setDiscount($request->user(), $invoice, $request->discountPaise(), $request->validated('discount_reason'));

        return back()->with('status', 'Discount saved.');
    }

    public function issue(Request $request, Invoice $invoice): RedirectResponse
    {
        $invoice = $this->invoices->issue($request->user(), $invoice);

        return to_route('billing.invoices.show', $invoice)->with('status', "Invoice {$invoice->invoice_no} issued.");
    }

    public function cancel(InvoiceCancelRequest $request, Invoice $invoice): RedirectResponse
    {
        $this->invoices->cancel($request->user(), $invoice, (string) $request->validated('reason'));

        return to_route('billing.invoices.show', $invoice)->with('status', 'Invoice cancelled.');
    }

    public function show(Request $request, Invoice $invoice): Response
    {
        Gate::authorize('view', $invoice);

        return Inertia::render('hms/billing/InvoiceShow', [
            ...$this->pages->invoice($invoice, $request->user()),
            'notice' => $request->session()->get('status'),
        ]);
    }

    /** Printable invoice (no app chrome). */
    public function print(Invoice $invoice): View
    {
        Gate::authorize('view', $invoice);
        $data = $this->pages->invoice($invoice, request()->user());

        return view('billing.invoice', [...$data, ...$this->pages->printHeader((int) $invoice->branch_id)]);
    }

    /** Waives the consultation fee of an encounter (reason required, audited `billing.fee.waived`). */
    public function waiveFee(FeeWaiveRequest $request, Encounter $encounter, FeeWaiverService $waivers): RedirectResponse
    {
        $waivers->waive($request->user(), $encounter, (string) $request->validated('reason'));

        return back()->with('status', 'Consultation fee waived.');
    }
}
