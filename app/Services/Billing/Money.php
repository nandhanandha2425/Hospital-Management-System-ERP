<?php

namespace App\Services\Billing;

use InvalidArgumentException;

/**
 * Rupee/paise conversion. Amounts are integer paise everywhere; rupees appear
 * only as user input (strict "1234" or "1234.5" / "1234.50") and in print views.
 * Mirrors resources/js/components/hms/money.ts.
 */
final class Money
{
    /** Largest accepted amount: Rs 9,99,99,999.99 (fits comfortably in a signed 64-bit integer). */
    public const MAX_PAISE = 9_999_999_999;

    /**
     * Regex for a rupee amount: digits, optional dot and one or two decimals. No signs, commas or spaces.
     * `\z`, not `$`: `$` also matches before a trailing newline, so "12\n" would pass.
     */
    public const RUPEE_PATTERN = '/^\d{1,8}(\.\d{1,2})?\z/';

    public static function isValidRupees(mixed $value): bool
    {
        return is_string($value) && preg_match(self::RUPEE_PATTERN, $value) === 1;
    }

    /** "1234.5" -> 123450. Throws on anything that is not a strict rupee amount. */
    public static function rupeesToPaise(string $rupees): int
    {
        if (! self::isValidRupees($rupees)) {
            throw new InvalidArgumentException('Enter an amount in rupees with at most two decimals.');
        }
        [$whole, $fraction] = array_pad(explode('.', $rupees, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    /** 123456789 -> "Rs 12,34,567.89" (Indian digit grouping). */
    public static function format(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $paise = abs($paise);
        $whole = (string) intdiv($paise, 100);
        $fraction = str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);
        if (strlen($whole) > 3) {
            $last3 = substr($whole, -3);
            $rest = substr($whole, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $whole = $rest.','.$last3;
        }

        return "{$sign}Rs {$whole}.{$fraction}";
    }

    /** 123450 -> "1234.50" (plain value for an input field). */
    public static function toRupeeString(int $paise): string
    {
        return intdiv($paise, 100).'.'.str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);
    }
}
