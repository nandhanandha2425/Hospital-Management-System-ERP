<?php

namespace App\Http\Controllers\Lab;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lab\ResultApproveRequest;
use App\Http\Requests\Lab\ResultReturnRequest;
use App\Models\LabResult;
use App\Services\Lab\ResultPages;
use App\Services\Lab\ResultService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Senior technician approval queue. The approver is always the signed-in
 * user; ResultService re-checks approver != entrant on the locked row.
 */
class ResultApprovalController extends Controller
{
    public function __construct(private readonly ResultService $results) {}

    public function index(ResultPages $pages): Response
    {
        Gate::authorize('viewApprovalQueue', LabResult::class);

        return Inertia::render('hms/lab/ApprovalQueue', [
            ...$pages->approvalQueue(request()->user()),
            'breadcrumbs' => [['title' => 'Result approval', 'href' => route('lab.results.approval-queue', absolute: false)]],
        ]);
    }

    public function approve(ResultApproveRequest $request, LabResult $result): RedirectResponse
    {
        $this->results->approve($result, $request->user());

        return redirect()->route('lab.results.approval-queue');
    }

    public function return(ResultReturnRequest $request, LabResult $result): RedirectResponse
    {
        $this->results->return($result, $request->user(), $request->validated('reason'));

        return redirect()->route('lab.results.approval-queue');
    }
}
