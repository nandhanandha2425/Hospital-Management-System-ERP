<?php

namespace App\Services\Lab;

use App\Enums\LabFlag;
use App\Models\LabTest;
use Illuminate\Validation\ValidationException;

/**
 * Computes the result flag on the SERVER from the test catalogue. Never
 * trust a flag sent by the browser.
 *
 * Numeric tests (inclusive bounds, critical checked first):
 *   value <= critical_low  -> critical_low
 *   value >= critical_high -> critical_high
 *   value <  ref_low       -> low
 *   value >  ref_high      -> high
 *   otherwise              -> normal
 * A value exactly AT a critical limit is treated as critical (fail safe);
 * a value exactly at a reference limit is normal.
 *
 * Non-numeric tests: `abnormal` when the value differs (trimmed, case-
 * insensitive) from `ref_text`; `normal` when it matches or no `ref_text`
 * is configured.
 */
final class ResultFlagger
{
    /** Plain decimal: optional minus, up to 8 integer digits, up to 4 decimals. */
    public const NUMERIC_PATTERN = '/\A-?\d{1,8}(\.\d{1,4})?\z/';

    /** Normalise and validate the typed value for the test. Throws a 422 on bad input. */
    public function normalise(LabTest $test, string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            throw ValidationException::withMessages(['value' => 'Enter a result.']);
        }

        if ($test->is_numeric && ! preg_match(self::NUMERIC_PATTERN, $value)) {
            throw ValidationException::withMessages(['value' => 'This test needs a number, for example 12.4.']);
        }

        if (mb_strlen($value) > 100) {
            throw ValidationException::withMessages(['value' => 'The result may not be longer than 100 characters.']);
        }

        return $value;
    }

    public function flag(LabTest $test, string $value): LabFlag
    {
        if (! $test->is_numeric) {
            $expected = trim((string) $test->ref_text);

            if ($expected === '' || mb_strtolower(trim($value)) === mb_strtolower($expected)) {
                return LabFlag::Normal;
            }

            return LabFlag::Abnormal;
        }

        $v = (float) $value;
        $limit = fn (mixed $bound): ?float => $bound === null || $bound === '' ? null : (float) $bound;

        $criticalLow = $limit($test->critical_low);
        $criticalHigh = $limit($test->critical_high);
        $refLow = $limit($test->ref_low);
        $refHigh = $limit($test->ref_high);

        return match (true) {
            $criticalLow !== null && $v <= $criticalLow => LabFlag::CriticalLow,
            $criticalHigh !== null && $v >= $criticalHigh => LabFlag::CriticalHigh,
            $refLow !== null && $v < $refLow => LabFlag::Low,
            $refHigh !== null && $v > $refHigh => LabFlag::High,
            default => LabFlag::Normal,
        };
    }

    /** The reference range as shown on reports, e.g. "13.00 - 17.00", "< 5.00", "Negative". */
    public function refRange(LabTest $test): ?string
    {
        if (! $test->is_numeric) {
            $text = trim((string) $test->ref_text);

            return $text === '' ? null : $text;
        }

        $low = $test->ref_low;
        $high = $test->ref_high;

        return match (true) {
            $low !== null && $high !== null => "{$low} - {$high}",
            $low !== null => ">= {$low}",
            $high !== null => "<= {$high}",
            default => null,
        };
    }
}
