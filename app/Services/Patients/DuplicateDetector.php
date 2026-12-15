<?php

namespace App\Services\Patients;

use App\Models\Patient;

/**
 * Finds existing patients in the same branch that may be the person being
 * registered or edited.
 *
 * - HARD: same branch + same normalized name + same DOB + same gender.
 * - POSSIBLE: same phonetic name + same gender + DOB equal / age within one
 *   year; or same normalized name + same mobile.
 * - A shared mobile on its own never matches (families share phones).
 * - A merged record is reported as its surviving record (follows
 *   `merged_into_id`), once.
 *
 * Reads across the branch scope on purpose (filtering by branch_id itself), so
 * it gives the same answer in HTTP requests, jobs and seeders.
 */
class DuplicateDetector
{
    private const CANDIDATE_LIMIT = 200;

    private const MAX_MERGE_HOPS = 10;

    /**
     * @param  list<int>  $excludeIds  patients that are "self" (when editing)
     * @return list<DuplicateMatch> hard matches first, then by patient id
     */
    public function find(PatientIdentity $identity, array $excludeIds = []): array
    {
        if ($identity->nameNormalized === '') {
            return [];
        }

        $candidates = Patient::acrossBranches()
            ->where('branch_id', $identity->branchId)
            ->where(function ($q) use ($identity) {
                $q->where('name_normalized', $identity->nameNormalized);
                if ($identity->namePhonetic !== '') {
                    $q->orWhere('name_phonetic', $identity->namePhonetic);
                }
            })
            ->orderBy('id')
            ->limit(self::CANDIDATE_LIMIT)
            ->get();

        /** @var array<int, array{patient: Patient, hard: bool, reasons: list<string>}> $found */
        $found = [];

        foreach ($candidates as $candidate) {
            $reasons = $this->reasons($identity, $candidate);
            if ($reasons === []) {
                continue;
            }

            $survivor = $this->survivor($candidate);
            if ($survivor === null || in_array((int) $survivor->id, $excludeIds, true)) {
                continue;
            }

            $id = (int) $survivor->id;
            $found[$id] ??= ['patient' => $survivor, 'hard' => false, 'reasons' => []];
            $found[$id]['hard'] = $found[$id]['hard'] || in_array(DuplicateMatch::REASON_SAME_IDENTITY, $reasons, true);
            $found[$id]['reasons'] = array_values(array_unique([...$found[$id]['reasons'], ...$reasons]));
        }

        $matches = array_map(fn (array $f) => new DuplicateMatch(
            $f['patient'],
            $f['hard'] ? DuplicateMatch::TIER_HARD : DuplicateMatch::TIER_POSSIBLE,
            $f['reasons'],
        ), array_values($found));

        usort($matches, fn (DuplicateMatch $a, DuplicateMatch $b) => [$a->isHard() ? 0 : 1, $a->patient->id] <=> [$b->isHard() ? 0 : 1, $b->patient->id]);

        return $matches;
    }

    /** Only the hard tier (the reception page's live check). @return list<DuplicateMatch> */
    public function findHard(PatientIdentity $identity, array $excludeIds = []): array
    {
        return array_values(array_filter($this->find($identity, $excludeIds), fn (DuplicateMatch $m) => $m->isHard()));
    }

    /** Follow merged_into_id to the surviving record (same branch), or null for a broken chain. */
    public function survivor(Patient $patient): ?Patient
    {
        $current = $patient;
        for ($hop = 0; $current->merged_into_id !== null; $hop++) {
            if ($hop >= self::MAX_MERGE_HOPS) {
                return null;
            }
            $current = Patient::acrossBranches()
                ->where('branch_id', $patient->branch_id)
                ->find($current->merged_into_id);
            if ($current === null) {
                return null;
            }
        }

        return $current;
    }

    /** @return list<string> */
    private function reasons(PatientIdentity $identity, Patient $candidate): array
    {
        $reasons = [];
        $sameName = $candidate->name_normalized === $identity->nameNormalized;
        $sameGender = $candidate->gender->value === $identity->gender;
        $candidateDob = PatientAge::date($candidate->dob);

        if ($sameName && $sameGender && $identity->dob !== null && $candidateDob !== null
            && $candidateDob->format('Y-m-d') === $identity->dob->format('Y-m-d')) {
            $reasons[] = DuplicateMatch::REASON_SAME_IDENTITY;
        }

        if ($sameGender && $identity->namePhonetic !== '' && $candidate->name_phonetic === $identity->namePhonetic
            && $this->ageClose($identity, $candidate, $candidateDob)) {
            $reasons[] = DuplicateMatch::REASON_SIMILAR_NAME_AGE;
        }

        if ($sameName && $identity->mobile !== null && $candidate->mobile === $identity->mobile) {
            $reasons[] = DuplicateMatch::REASON_SAME_NAME_MOBILE;
        }

        return $reasons;
    }

    private function ageClose(PatientIdentity $identity, Patient $candidate, mixed $candidateDob): bool
    {
        if ($identity->dob !== null && $candidateDob !== null) {
            return abs($identity->dob->diffInDays($candidateDob)) <= 366;
        }

        $theirs = PatientAge::years($candidateDob, $candidate->age_years_approx, $candidate->created_at);

        return $identity->ageYears !== null && $theirs !== null && abs($identity->ageYears - $theirs) <= 1;
    }
}
