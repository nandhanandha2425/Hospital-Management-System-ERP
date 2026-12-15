<?php

namespace App\Services\Patients;

/**
 * Indian mobile numbers: 10 digits starting 6-9. Accepts an optional +91,
 * 91 or 0 prefix and spaces, dashes, dots or brackets, and stores the bare
 * 10 digits. Masks as `98XXXX0142` (first 2 and last 4 digits).
 */
final class MobileNumber
{
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $digits = (string) preg_replace('/[\s\-.()]+/', '', trim((string) $value));

        if (str_starts_with($digits, '+91')) {
            $digits = substr($digits, 3);
        } elseif (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) === 1 ? $digits : null;
    }

    public static function mask(?string $mobile): string
    {
        if ($mobile === null || strlen($mobile) < 6) {
            return '';
        }

        return substr($mobile, 0, 2).str_repeat('X', strlen($mobile) - 6).substr($mobile, -4);
    }
}
