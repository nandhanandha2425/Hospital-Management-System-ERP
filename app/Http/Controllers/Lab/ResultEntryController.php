<?php

namespace App\Http\Controllers\Lab;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lab\ResultAmendRequest;
use App\Http\Requests\Lab\ResultStoreRequest;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Services\Lab\ResultPages;
use App\Services\Lab\ResultService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Technician bench: items awaiting a result, entry and amendment. Values are never logged. */
class ResultEntryController extends Controller
{
    public function __construct(private readonly ResultService $results) {}

    public function index(ResultPages $pages): Response
    {
        Gate::authorize('viewEntryQueue', LabResult::class);

        return Inertia::render('hms/lab/ResultEntry', [
            ...$pages->entry(),
            'breadcrumbs' => [['title' => 'Result entry', 'href' => route('lab.results.entry', absolute: false)]],
        ]);
    }

    public function store(ResultStoreRequest $request, LabOrderItem $item): RedirectResponse
    {
        $this->results->enter($item, $request->user(), $request->validated('value'), $request->validated('comment'));

        return back();
    }

    public function amend(ResultAmendRequest $request, LabOrderItem $item): RedirectResponse
    {
        $this->results->amend(
            $item,
            $request->user(),
            $request->validated('value'),
            $request->validated('comment'),
            $request->validated('amend_reason'),
        );

        return redirect()->route('lab.results.show', $item);
    }
}
