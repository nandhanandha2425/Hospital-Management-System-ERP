<?php

namespace App\Http\Controllers\Lab;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lab\ResultReleaseRequest;
use App\Models\LabResult;
use App\Services\Lab\ResultPages;
use App\Services\Lab\ResultService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Release to the patient (docs/lab-results.md). Approval by a second lab
 * technician shows a result to the doctor; only the treating doctor's release
 * shows it in the patient portal. The releaser is always the signed-in user.
 */
class ResultReleaseController extends Controller
{
    public function __construct(private readonly ResultService $results) {}

    /** The doctor's results inbox: approved results to release, and recent releases. */
    public function index(Request $request, ResultPages $pages): Response
    {
        Gate::authorize('viewReleaseInbox', LabResult::class);

        return Inertia::render('hms/lab/MyResults', [
            ...$pages->doctorInbox($request->user()),
            'breadcrumbs' => [['title' => 'Lab results', 'href' => route('lab.results.mine', absolute: false)]],
        ]);
    }

    public function release(ResultReleaseRequest $request, LabResult $result): RedirectResponse
    {
        $this->results->release($result, $request->user());

        return back();
    }
}
