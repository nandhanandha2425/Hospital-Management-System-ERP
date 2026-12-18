<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\OutstandingReport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Outstanding balances per patient (`billing.invoices.view`). Viewing is audited by the route. */
class OutstandingController extends Controller
{
    public function __invoke(Request $request, OutstandingReport $report): Response
    {
        $validated = $request->validate(['uhid' => ['nullable', 'string', 'max:30']]);

        return Inertia::render('hms/billing/Outstanding', [
            ...$report->build($validated['uhid'] ?? null),
            'breadcrumbs' => [['title' => 'Outstanding balances', 'href' => route('billing.outstanding', absolute: false)]],
        ]);
    }
}
