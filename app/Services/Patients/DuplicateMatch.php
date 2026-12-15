<?php

namespace App\Services\Patients;

use App\Models\Patient;

/**
 * One existing patient the duplicate detector matched, with why and how sure.
 *
 * Tiers: `hard` (same branch + normalized name + DOB + gender: blocks saving)
 * and `possible` (similar-sounding name + gender + DOB/age within a year, or
 * same normalized name + same mobile). Both need a decision to proceed.
 */
final class DuplicateMatch
{
    public const TIER_HARD = 'hard';

    public const TIER_POSSIBLE = 'possible';

    /** Same normalized name, DOB and gender. */
    public const REASON_SAME_IDENTITY = 'same_name_dob_gender';

    /** Same phonetic name and gender, DOB equal or age within 1 year. */
    public const REASON_SIMILAR_NAME_AGE = 'similar_name_gender_age';

    /** Same normalized name and the same mobile number. */
    public const REASON_SAME_NAME_MOBILE = 'same_name_mobile';

    /** Lost the save-time race on the unique dedup key. */
    public const REASON_SAME_DEDUP_KEY = 'same_dedup_key';

    /** @param list<string> $reasons */
    public function __construct(
        public readonly Patient $patient,
        public readonly string $tier,
        public readonly array $reasons,
    ) {}

    public function isHard(): bool
    {
        return $this->tier === self::TIER_HARD;
    }

    /**
     * Which identity fields matched, for the UI's "matched on" line.
     *
     * @return list<string>
     */
    public function matchedOn(): array
    {
        if ($this->isHard()) {
            return ['name', 'dob', 'sex'];
        }

        $fields = [];
        foreach ($this->reasons as $reason) {
            $fields = [...$fields, ...match ($reason) {
                self::REASON_SIMILAR_NAME_AGE => ['similar_name', 'sex', 'similar_age'],
                self::REASON_SAME_NAME_MOBILE => ['name', 'mobile'],
                default => [],
            }];
        }

        return array_values(array_unique($fields));
    }
}
