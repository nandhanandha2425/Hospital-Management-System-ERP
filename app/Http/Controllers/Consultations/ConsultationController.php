<?php

namespace App\Http\Controllers\Consultations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Consultations\OpenConsultationRequest;
use App\Http\Requests\Consultations\SaveDraftRequest;
use App\Http\Requests\Consultations\SignConsultationRequest;
use App\Http\Requests\Consultations\StoreAddendumRequest;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Services\Consultations\ConsultationPage;
use App\Services\Consultations\ConsultationService;
use App\Services\Consultations\DraftConflict;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Authorization lives in the form requests and `Gate::authorize` (policies),
 * on top of the `can:consultations.*` route middleware. Note text is never
 * logged or audited here.
 */
class ConsultationController extends Controller
{
    public function __construct(private readonly ConsultationService $consultations) {}

    /** Start or resume the consultation for the doctor's own encounter, then show it. */
    public function open(OpenConsultationRequest $request, Encounter $encounter): RedirectResponse
    {
        $consultation = $this->consultations->open($encounter, $request->user(), $request->validated('reason'));

        return redirect()->route('consultations.show', $consultation);
    }

    public function show(Request $request, Consultation $consultation, ConsultationPage $page): Response
    {
        Gate::authorize('view', $consultation);

        return Inertia::render('hms/doctor/Consultation', [
            ...$page->props($consultation, $request->user()),
            'breadcrumbs' => [['title' => 'Consultation', 'href' => '#']],
        ]);
    }

    /** Autosave (JSON). 409 with the stored draft when it changed elsewhere. */
    public function saveDraft(SaveDraftRequest $request, Consultation $consultation, ConsultationPage $page): JsonResponse
    {
        try {
            $saved = $this->consultations->saveDraft(
                $consultation,
                $request->user(),
                $request->safe()->except('version'),
                $request->validated('version'),
            );
        } catch (DraftConflict $conflict) {
            return response()->json([
                'message' => $conflict->getMessage(),
                'current' => $page->note($conflict->current),
            ], 409);
        }

        return response()->json([
            'saved_at' => $saved->updated_at?->toIso8601String(),
            'version' => ConsultationService::version($saved),
        ]);
    }

    public function sign(SignConsultationRequest $request, Consultation $consultation): RedirectResponse
    {
        $this->consultations->sign(
            $consultation,
            $request->user(),
            $request->safe()->except('version'),
            $request->validated('version'),
        );

        return redirect()->route('consultations.show', $consultation);
    }

    public function storeAddendum(StoreAddendumRequest $request, Consultation $consultation): RedirectResponse
    {
        $this->consultations->addAddendum($consultation, $request->user(), $request->validated('text'));

        return redirect()->route('consultations.show', $consultation);
    }
}
