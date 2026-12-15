<?php

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientDataRequest;
use App\Models\Patient;
use App\Services\Patients\DuplicateMatch;
use App\Services\Patients\PatientPresenter;
use App\Services\Patients\PatientRegistrationService;
use App\Services\Patients\PatientSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Reception search page plus the JSON search other modules' pickers use.
 *
 * - GET  /patients/search          page (no query) | JSON when `?q=` is given
 * - POST /patients/search          {query}: page with results (keeps the query out of the URL);
 *                                  JSON for non-Inertia JSON clients
 * - POST /patients/check-duplicate {full_name, sex, dob}: page with `duplicate_match`
 *
 * The query text is never logged or audited (only its type and the count).
 */
class PatientSearchController extends Controller
{
    public function __construct(
        private readonly PatientSearchService $search,
        private readonly PatientPresenter $presenter,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        if ($request->has('q') && ! $request->header('X-Inertia')) {
            return $this->json($request, (string) $request->query('q', ''));
        }

        return $this->page($request, $request->has('q') ? $this->results($request, (string) $request->query('q', '')) : []);
    }

    public function submit(Request $request): Response|JsonResponse
    {
        $request->validate(['query' => ['required', 'string', 'max:100']]);
        $query = (string) $request->input('query');

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return $this->json($request, $query);
        }

        return $this->page($request, $this->results($request, $query), searched: true);
    }

    public function checkDuplicate(Request $request, PatientRegistrationService $patients): Response|JsonResponse
    {
        $data = $request->validate([
            'full_name' => ['required_without:name', 'nullable', 'string', 'max:150'],
            'name' => ['required_without:full_name', 'nullable', 'string', 'max:150'],
            'sex' => ['required_without:gender', 'nullable', 'string', 'in:male,female,other'],
            'gender' => ['required_without:sex', 'nullable', 'string', 'in:male,female,other'],
            'dob' => ['required', 'date_format:Y-m-d'],
        ]);

        // The live check is the hard rule only (name + DOB + gender), never mobile.
        $matches = array_values(array_filter($patients->check([
            'name' => $data['name'] ?? $data['full_name'],
            'gender' => $data['gender'] ?? $data['sex'],
            'dob' => $data['dob'],
        ], $request->user()), fn (DuplicateMatch $m) => $m->isHard()));

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['matches' => array_map(fn ($m) => $this->presenter->match($m), $matches)]);
        }

        return $this->page($request, [], duplicateMatch: $matches === [] ? null : [
            'patient' => $this->presenter->summary($matches[0]->patient),
            'matched_on' => ['name', 'dob', 'sex'],
        ]);
    }

    private function json(Request $request, string $query): JsonResponse
    {
        $results = $this->search->search($query, $request->user());

        return response()->json([
            'data' => $results->map(fn (Patient $p) => $this->presenter->searchItem($p))->values(),
            'meta' => [
                'query_type' => $this->search->queryType($query),
                'count' => $results->count(),
                'limit' => PatientSearchService::LIMIT,
            ],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function results(Request $request, string $query): array
    {
        return $this->search->search($query, $request->user())
            ->map(fn (Patient $p) => $this->presenter->summary($p))
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @param  array<string, mixed>|null  $duplicateMatch
     */
    private function page(Request $request, array $results, bool $searched = false, ?array $duplicateMatch = null): Response
    {
        return Inertia::render('hms/reception/PatientSearch', self::pageProps($request, [
            'query' => $searched ? (string) $request->input('query', '') : '',
            'searched' => $searched || $request->has('q'),
            'results' => $results,
            'duplicate_match' => $duplicateMatch ?? $request->session()->get('patients.duplicate_match'),
        ]));
    }

    /**
     * Props shared by every render of the reception page.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function pageProps(Request $request, array $overrides = []): array
    {
        return [
            'query' => '',
            'searched' => false,
            'results' => [],
            'duplicate_match' => $request->session()->get('patients.duplicate_match'),
            'prefill' => self::registrationPrefill($request),
            'patient' => null,
            'status' => $request->session()->get('status'),
            'can_register' => $request->user()?->can('create', Patient::class) ?? false,
            'guardian_relations' => ['Father', 'Mother', 'Spouse', 'Son', 'Daughter', 'Brother', 'Sister', 'Grandparent', 'Other'],
            'id_types' => [
                ['value' => 'abha', 'label' => 'ABHA number (stored as reference only)'],
            ],
            'endpoints' => [
                'search' => route('patients.search.submit'),
                'check_duplicate' => route('patients.check-duplicate'),
                'register' => route('patients.store'),
                'select_patient' => route('patients.select'),
            ],
            'breadcrumbs' => [['title' => 'Patients', 'href' => route('patients.search')]],
            ...$overrides,
        ];
    }

    /** @return array<string, string>|null */
    private static function registrationPrefill(Request $request): ?array
    {
        $old = $request->old();
        foreach (PatientDataRequest::ALIASES as $field => $alias) {
            if (! array_key_exists($alias, $old) && array_key_exists($field, $old)) {
                $old[$alias] = $old[$field];
            }
        }
        if (! array_key_exists('id_type', $old) && isset($old['abha_id'])) {
            $old['id_type'] = 'abha';
        }

        $fields = array_intersect_key($old, array_flip([
            'full_name', 'sex', 'dob', 'approx_age_years', 'mobile',
            'guardian_name', 'guardian_relation', 'id_type', 'id_number',
        ]));

        return $fields === [] ? null : array_map(fn ($value) => is_scalar($value) ? (string) $value : '', $fields);
    }
}
