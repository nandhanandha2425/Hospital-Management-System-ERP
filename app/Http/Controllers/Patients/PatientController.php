<?php

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\MergePatientRequest;
use App\Http\Requests\Patients\PatientDataRequest;
use App\Http\Requests\Patients\StorePatientRequest;
use App\Http\Requests\Patients\UpdatePatientRequest;
use App\Models\Patient;
use App\Services\Patients\DuplicateDetector;
use App\Services\Patients\DuplicatePatientException;
use App\Services\Patients\PatientMergeService;
use App\Services\Patients\PatientPresenter;
use App\Services\Patients\PatientRegistrationService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Register, view, edit and merge patients. Every route has `can:` middleware
 * and a policy check; another branch's patient is a 404 (branch scope).
 * Responses are JSON for JSON clients and Inertia redirects for the
 * reception page. Names and mobiles never appear in URLs or logs.
 */
class PatientController extends Controller
{
    public function __construct(
        private readonly PatientRegistrationService $patients,
        private readonly PatientPresenter $presenter,
    ) {}

    public function store(StorePatientRequest $request): JsonResponse|RedirectResponse
    {
        $result = $this->guarded($request, fn () => $this->patients->register(
            $request->patientData(),
            $request->user(),
            $request->decision(),
        ));
        if (! $result instanceof Patient) {
            return $result;
        }

        if ($this->wantsJson($request)) {
            return response()->json(
                ['patient' => $this->presenter->searchItem($result), 'created' => $result->wasRecentlyCreated],
                $result->wasRecentlyCreated ? HttpResponse::HTTP_CREATED : HttpResponse::HTTP_OK,
            );
        }

        return redirect()->route('patients.show', $result)
            ->with('status', $result->wasRecentlyCreated ? 'Patient registered.' : 'Existing record selected.');
    }

    public function show(Request $request, Patient $patient, DuplicateDetector $detector): Response|JsonResponse|RedirectResponse
    {
        Gate::authorize('view', $patient);

        if ($patient->merged_into_id !== null && ! $this->wantsJson($request)) {
            $survivor = $detector->survivor($patient);
            if ($survivor !== null) {
                return redirect()->route('patients.show', $survivor);
            }
        }

        $detail = $this->presenter->detail($patient->loadMax('encounters', 'token_date'), $request->user());

        if ($this->wantsJson($request)) {
            return response()->json(['patient' => $detail]);
        }

        return Inertia::render('hms/reception/PatientSearch', PatientSearchController::pageProps($request, [
            'patient' => $detail,
            'duplicate_match' => null,
        ]));
    }

    public function update(UpdatePatientRequest $request, Patient $patient): JsonResponse|RedirectResponse
    {
        $result = $this->guarded($request, fn () => $this->patients->update(
            $patient,
            $request->patientData(),
            $request->user(),
            $request->decision(),
        ));
        if (! $result instanceof Patient) {
            return $result;
        }

        if ($this->wantsJson($request)) {
            return response()->json(['patient' => $this->presenter->detail($result, $request->user())]);
        }

        return redirect()->route('patients.show', $result)->with('status', 'Patient updated.');
    }

    /** Selecting a search result or "Use existing record": continue with that patient (its survivor if merged). */
    public function select(Request $request, DuplicateDetector $detector): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['patient_id' => ['required', 'integer']]);
        $patient = Patient::query()->findOrFail($data['patient_id']);
        Gate::authorize('view', $patient);
        $patient = $detector->survivor($patient) ?? $patient;

        return $this->wantsJson($request)
            ? response()->json(['patient' => $this->presenter->searchItem($patient)])
            : redirect()->route('patients.show', $patient);
    }

    public function merge(MergePatientRequest $request, Patient $patient, PatientMergeService $merger): JsonResponse|RedirectResponse
    {
        $survivor = Patient::query()->findOrFail($request->integer('survivor_id'));
        Gate::authorize('merge', $survivor);

        $survivor = $merger->merge($patient, $survivor, (string) $request->input('reason'), $request->user());

        if ($this->wantsJson($request)) {
            return response()->json([
                'merged_patient_id' => (int) $patient->id,
                'survivor' => $this->presenter->searchItem($survivor),
            ]);
        }

        return redirect()->route('patients.show', $survivor)->with('status', 'Records merged.');
    }

    /**
     * Run a write, turning validation and duplicate outcomes into the
     * response this client expects.
     *
     * @param  Closure(): Patient  $write
     */
    private function guarded(PatientDataRequest $request, Closure $write): Patient|JsonResponse|RedirectResponse
    {
        try {
            return $write();
        } catch (ValidationException $e) {
            throw $request->remap($e);
        } catch (DuplicatePatientException $e) {
            if ($this->wantsJson($request)) {
                return $e->toJsonResponse();
            }

            $first = $e->matches[0];
            $request->session()->flash('patients.duplicate_match', [
                'patient' => $this->presenter->summary($first->patient),
                'matched_on' => array_values(array_intersect($first->matchedOn(), ['name', 'dob', 'sex'])),
            ]);

            throw $request->remap(ValidationException::withMessages([
                'name' => $e->hasHardMatch()
                    ? 'A patient with the same name, date of birth and gender is already registered. Use the existing record or give an override reason.'
                    : 'A similar patient may already be registered. Use the existing record or give an override reason.',
            ]));
        }
    }

    private function wantsJson(Request $request): bool
    {
        return $request->expectsJson() && ! $request->header('X-Inertia');
    }
}
