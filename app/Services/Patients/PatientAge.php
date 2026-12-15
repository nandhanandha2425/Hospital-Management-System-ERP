<?php

namespace App\Services\Patients;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Age helpers. "Today" is the hospital's local date (Asia/Kolkata).
 * An approximate age recorded at registration grows with time since then.
 */
final class PatientAge
{
    public const TIMEZONE = 'Asia/Kolkata';

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    public static function date(DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        $date = $value instanceof DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);

        return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE) ?: null;
    }

    public static function fromDob(DateTimeInterface|string|null $dob): ?int
    {
        $date = self::date($dob);

        return $date === null ? null : (int) $date->diffInYears(self::today());
    }

    /** Current age in whole years from the DOB, or the approximate age advanced by time since it was recorded. */
    public static function years(DateTimeInterface|string|null $dob, ?int $approx, DateTimeInterface|string|null $recordedAt = null): ?int
    {
        if (($years = self::fromDob($dob)) !== null) {
            return $years;
        }
        if ($approx === null) {
            return null;
        }

        $since = self::date($recordedAt);

        return $approx + ($since === null ? 0 : max(0, (int) $since->diffInYears(self::today())));
    }

    /** "36 y", "8 m", "12 d", or "~45 y" for an approximate age. */
    public static function label(DateTimeInterface|string|null $dob, ?int $approx, DateTimeInterface|string|null $recordedAt = null): string
    {
        $date = self::date($dob);
        if ($date !== null) {
            $today = self::today();
            $years = (int) $date->diffInYears($today);
            if ($years >= 1) {
                return $years.' y';
            }
            $months = (int) $date->diffInMonths($today);

            return $months >= 1 ? $months.' m' : max(0, (int) $date->diffInDays($today)).' d';
        }

        $years = self::years(null, $approx, $recordedAt);

        return $years === null ? '' : '~'.$years.' y';
    }
}
