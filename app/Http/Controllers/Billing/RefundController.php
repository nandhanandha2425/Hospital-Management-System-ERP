<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\RefundApproveRequest;
use App\Http\Requests\Billing\RefundRejectRequest;
use App\Http\Requests\Billing\RefundStoreRequest;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\Billing\RefundPages;
use App\Services\Billing\RefundService;
use App\Services\Dashboard\DashboardStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Refunds: request (billing), approve/reject (a DIFFERENT user with
 * `billing.refunds.approve`). The requester and decider are always the
 * signed-in user; RefundService re-checks everything on locked rows.
 * JSON callers get JSON (409 on a decided refund); Inertia callers are sent back.
 */
class RefundController extends Controller
{
    public function __construct(private readonly RefundService $refunds) {}

    public function index(Request $request, RefundPages $pages): Response
    {
        Gate::authorize('viewAny', Refund::class);

        return Inertia::render('hms/billing/RefundList', [
            ...$pages->index($request->user(), (string) $request->query('status', 'requested')),
            'breadcrumbs' => [['title' => 'Refunds', 'href' => route('billing.refunds.index', absolute: false)]],
        ]);
    }

    public function forInvoice(Request $request, Invoice $invoice, RefundPages $pages): JsonResponse
    {
        Gate::authorize('viewForInvoice', [Refund::class, $invoice]);

        return response()->json($pages->forInvoice($invoice, $request->user()));
    }

    public function store(RefundStoreRequest $request, Payment $payment): JsonResponse|RedirectResponse
    {
        $refund = $this->refunds->request(
            $payment,
            $request->user(),
            (int) $request->validated('amount_paise'),
            (string) $request->validated('reason'),
            $request->validated('idempotency_key'),
        );

        return $request->wantsJson()
            ? response()->json(['id' => (string) $refund->id, 'status' => $refund->status->value], 201)
            : back();
    }

    public function approve(RefundApproveRequest $request, Refund $refund): JsonResponse|RedirectResponse
    {
        $refund = $this->refunds->approve(
            $refund,
            $request->user(),
            (string) $request->validated('refund_method'),
            $request->validated('decision_note'),
        );

        return $request->wantsJson() ? response()->json(['id' => (string) $refund->id, 'status' => $refund->status->value]) : back();
    }

    public function reject(RefundRejectRequest $request, Refund $refund): JsonResponse|RedirectResponse
    {
        $refund = $this->refunds->reject($refund, $request->user(), (string) $request->validated('decision_note'));

        return $request->wantsJson() ? response()->json(['id' => (string) $refund->id, 'status' => $refund->status->value]) : back();
    }

    /** Count for the admin dashboard card: requested refunds this user may decide. */
    public function pending(Request $request, DashboardStats $stats): JsonResponse
    {
        return response()->json(['awaiting_approval' => $stats->adminRefunds($request->user())]);
    }
}
