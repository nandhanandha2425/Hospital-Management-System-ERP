<?php

namespace App\Http\Controllers\Lab;

use App\Http\Controllers\Controller;
use App\Models\Encounter;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Services\Lab\ResultPages;
use App\Services\Lab\ResultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read side. Doctors see ONLY approved results; lab staff see every version.
 * Opening a result page is audited (`lab.result.viewed`).
 */
class ResultViewController extends Controller
{
    public function __construct(private readonly ResultService $results) {}

    /** JSON for the doctor's LabResultsPanel. */
    public function forEncounter(Request $request, Encounter $encounter): JsonResponse
    {
        Gate::authorize('viewForEncounter', [LabResult::class, $encounter]);

        return response()->json($this->results->forEncounter($encounter, $request->user()));
    }

    public function show(Request $request, LabOrderItem $item, ResultPages $pages): Response
    {
        Gate::authorize('viewItem', [LabResult::class, $item]);

        $props = $pages->show($item, $request->user());
        // A clinician asking for an item with no approved result gets the same answer as a missing one.
        abort_if($props === null, 404);

        $shown = ResultService::seesAllVersions($request->user())
            ? $item->results->sortByDesc('version')->first()
            : $this->results->currentApproved($item);

        if ($shown instanceof LabResult) {
            $this->results->recordView($item, $shown, $request->user());
        }

        return Inertia::render('hms/lab/ResultShow', [
            ...$props,
            'breadcrumbs' => [['title' => 'Lab result', 'href' => '#']],
        ]);
    }
}
