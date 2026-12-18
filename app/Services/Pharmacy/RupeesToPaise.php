<?php

namespace App\Services\Pharmacy;

use InvalidArgumentException;

/**
 * Converts a rupee amount typed by staff ("10", "10.5", "0.50") to integer paise
 * with string arithmetic only. No floats, so there is nothing to round: more than
 * two decimals, exponents, signs, separators and blanks are rejected outright.
 */
final class RupeesToPaise
{
    /** Up to 7 whole-rupee digits and at most 2 decimals, e.g. 9999999.99. */
    public const PATTERN = '/^\d{1,7}(\.\d{1,2})?$/';

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }

    public static function convert(string $rupees): int
    {
        if (! self::isValid($rupees)) {
            throw new InvalidArgumentException('Not a valid rupee amount.');
        }

        [$whole, $fraction] = array_pad(explode('.', $rupees, 2), 2, '');

        return ((int) $whole) * 100 + (int) str_pad($fraction, 2, '0');
    }
}
