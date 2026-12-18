<?php

namespace App\Services\Pharmacy;

/**
 * Prescribed quantity = ceil(dose_count * doses_per_day * duration_days), in dispensing units
 * (tablets, capsules, sachets...). Returns null whenever any part cannot be read with certainty;
 * the pharmacist then enters the total (1-999) and that entry is audited.
 *
 * - dose_count: the leading number of the dose ("1 tablet" = 1, "1/2 tab" = 0.5, "2" = 2). A dose measured
 *   in a volume or weight ("5 ml", "10 drops", "500 mg") is not a count of units and returns null.
 * - doses_per_day: plain words ("twice daily", "three times a day") or "OD" 1, "BD"/"BID" 2, "TDS"/"TID" 3, "QID"/"QDS" 4, "HS" 1, "SOS"/"PRN" 1 (the cap for
 *   an as-needed line is one dose a day for the duration), or a slot pattern "1-0-1" / "1-1-1-1" / "1/2-0-1"
 *   where the slots are added up ("1-0-1" = 2, "2-0-2" = 4).
 */
final class QuantityCalculator
{
    public const MAX = 999;

    private const PER_DAY = [
        'OD' => 1, 'QD' => 1, 'HS' => 1, 'SOS' => 1, 'PRN' => 1,
        'BD' => 2, 'BID' => 2,
        'TDS' => 3, 'TID' => 3,
        'QID' => 4, 'QDS' => 4,
    ];

    /** Plain-English frequencies doctors type, after lower-casing and collapsing spaces. */
    private const WORDS = [
        'once daily' => 1, 'once a day' => 1, 'one time a day' => 1, 'daily' => 1, 'every day' => 1,
        'at night' => 1, 'at bedtime' => 1, 'bedtime' => 1,
        'twice daily' => 2, 'twice a day' => 2, 'two times a day' => 2, '2 times a day' => 2,
        'thrice daily' => 3, 'three times daily' => 3, 'three times a day' => 3, '3 times a day' => 3,
        'four times daily' => 4, 'four times a day' => 4, '4 times a day' => 4,
    ];

    /** Units that are counted one by one. Anything else after the number makes the dose unparseable. */
    private const COUNT_UNITS = [
        '', 'tab', 'tabs', 'tablet', 'tablets', 'cap', 'caps', 'capsule', 'capsules',
        'unit', 'units', 'no', 'nos', 'sachet', 'sachets', 'pc', 'pcs', 'piece', 'pieces',
    ];

    public function prescribed(?string $dose, ?string $frequency, ?int $durationDays): ?int
    {
        $count = $this->doseCount($dose);
        $perDay = $this->dosesPerDay($frequency);
        if ($count === null || $perDay === null || $durationDays === null || $durationDays < 1) {
            return null;
        }

        $total = (int) ceil(round($count * $perDay * $durationDays, 6));

        return $total >= 1 ? $total : null;
    }

    public function doseCount(?string $dose): ?float
    {
        $dose = strtolower(trim((string) $dose));
        if (! preg_match('/^(\d+(?:\.\d+)?|\d+\/\d+|½|¼)\s*([a-z.]*)$/u', $dose, $m)) {
            return null;
        }
        $unit = rtrim($m[2], '.');
        if (! in_array($unit, self::COUNT_UNITS, true)) {
            return null;
        }
        $count = $this->number($m[1]);

        return $count !== null && $count > 0 ? $count : null;
    }

    public function dosesPerDay(?string $frequency): ?float
    {
        $plain = strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $frequency)));
        if (isset(self::WORDS[$plain])) {
            return (float) self::WORDS[$plain];
        }
        $frequency = strtoupper(trim((string) $frequency));
        if ($frequency === '') {
            return null;
        }
        if (isset(self::PER_DAY[$frequency])) {
            return (float) self::PER_DAY[$frequency];
        }

        $slots = preg_split('/\s*-\s*/', $frequency) ?: [];
        if (count($slots) < 2 || count($slots) > 4) {
            return null;
        }
        $sum = 0.0;
        foreach ($slots as $slot) {
            $value = $this->number($slot);
            if ($value === null) {
                return null;
            }
            $sum += $value;
        }

        return $sum > 0 ? $sum : null;
    }

    private function number(string $text): ?float
    {
        return match (true) {
            $text === '½' => 0.5,
            $text === '¼' => 0.25,
            (bool) preg_match('/^\d+(\.\d+)?$/', $text) => (float) $text,
            (bool) preg_match('/^(\d+)\/(\d+)$/', $text, $m) && (int) $m[2] > 0 => (int) $m[1] / (int) $m[2],
            default => null,
        };
    }
}
