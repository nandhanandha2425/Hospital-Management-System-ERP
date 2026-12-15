<?php

namespace App\Services\Patients;

use App\Models\Patient;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Patient lookup for the reception page and other modules' pickers.
 *
 * The query type is detected from the text:
 * - `uhid`   e.g. "br1-000231": exact, case-insensitive;
 * - `mobile` 10 digits (optional +91/0, spaces): exact on the normalized number;
 * - `name`   anything else: normalized prefix/contains, plus a word-level
 *            phonetic match (Varma finds Verma).
 *
 * Results are limited to the user's branches (or one of them), at most 20,
 * merged records are replaced by their survivor, and ordering is
 * deterministic (best match first, then name, then id). Encrypted columns
 * are never searched. Each search is audited as `patient.searched` with the
 * query TYPE and result COUNT only, never the query text.
 */
class PatientSearchService
{
    public const LIMIT = 20;

    public const MIN_NAME_LENGTH = 2;

    public function __construct(
        private readonly PatientNameNormalizer $normalizer,
        private readonly DuplicateDetector $detector,
        private readonly AuditLogger $audit,
    ) {}

    /** @return 'uhid'|'mobile'|'name'|'empty' */
    public function queryType(string $query): string
    {
        $query = trim($query);
        if (preg_match('/^[A-Za-z][A-Za-z0-9]{0,9}-\d{1,9}$/', $query) === 1) {
            return 'uhid';
        }
        if (preg_match('/^[+\d][\d\s\-.()]*$/', $query) === 1) {
            return MobileNumber::normalize($query) !== null ? 'mobile' : 'empty';
        }

        return mb_strlen($this->normalizer->normalize($query)) >= self::MIN_NAME_LENGTH ? 'name' : 'empty';
    }

    /**
     * @param  int|null  $branchId  limit to one of the user's branches (default: all of them)
     * @return Collection<int, Patient>
     */
    public function search(string $query, User $user, ?int $branchId = null, bool $audit = true): Collection
    {
        $type = $this->queryType($query);
        $branchIds = $branchId !== null
            ? array_values(array_intersect([$branchId], $user->branchIds()))
            : $user->branchIds();

        $results = ($type === 'empty' || $branchIds === [] || ! $user->hasPermission('patients.view'))
            ? collect()
            : $this->run($type, trim($query), $branchIds);

        if ($audit) {
            $this->audit->record('patient.searched', null, metadata: [
                'query_type' => $type,
                'result_count' => $results->count(),
            ], userId: $user->id);
        }

        return $results;
    }

    /**
     * @param  list<int>  $branchIds
     * @return Collection<int, Patient>
     */
    private function run(string $type, string $query, array $branchIds): Collection
    {
        $base = Patient::acrossBranches()->whereIn('branch_id', $branchIds);

        $base = match ($type) {
            'uhid' => $base->where('uhid', strtoupper($query))->orderBy('id'),
            'mobile' => $base->where('mobile', MobileNumber::normalize($query))->orderBy('name_normalized')->orderBy('id'),
            default => $this->nameQuery($base, $query),
        };

        $survivors = [];
        foreach ($base->limit(self::LIMIT * 2)->get() as $patient) {
            $survivor = $patient->merged_into_id === null ? $patient : $this->detector->survivor($patient);
            if ($survivor !== null && in_array((int) $survivor->branch_id, $branchIds, true)) {
                $survivors[(int) $survivor->id] ??= $survivor;
            }
            if (count($survivors) >= self::LIMIT) {
                break;
            }
        }

        $ids = array_keys($survivors);

        // Reload in the same order with the last visit date for the result cards.
        $withVisits = Patient::acrossBranches()->whereKey($ids)->withMax('encounters', 'token_date')->get()->keyBy('id');

        return collect($ids)->map(fn (int $id) => $withVisits[$id] ?? $survivors[$id])->values();
    }

    /**
     * Name search. The stored columns hold only [a-z ] so no LIKE escaping is needed.
     *
     * @param  Builder<Patient>  $base
     * @return Builder<Patient>
     */
    private function nameQuery(Builder $base, string $query): Builder
    {
        $normalized = $this->normalizer->normalize($query);
        $tokens = $this->normalizer->phoneticTokens($query);

        return $base
            ->where(function (Builder $q) use ($normalized, $tokens) {
                $q->where('name_normalized', 'like', $normalized.'%')
                    ->orWhere('name_normalized', 'like', '%'.$normalized.'%');

                if ($tokens !== []) {
                    $q->orWhere(function (Builder $p) use ($tokens) {
                        foreach ($tokens as $token) {
                            // Whole phonetic word anywhere in the sorted key.
                            $p->where(fn (Builder $w) => $w->where('name_phonetic', $token)
                                ->orWhere('name_phonetic', 'like', $token.' %')
                                ->orWhere('name_phonetic', 'like', '% '.$token)
                                ->orWhere('name_phonetic', 'like', '% '.$token.' %'));
                        }
                    });
                }
            })
            ->orderByRaw(
                'CASE WHEN name_normalized = ? THEN 0 WHEN name_normalized LIKE ? THEN 1 WHEN name_normalized LIKE ? THEN 2 ELSE 3 END',
                [$normalized, $normalized.'%', '%'.$normalized.'%'],
            )
            ->orderBy('name_normalized')
            ->orderBy('id');
    }
}
