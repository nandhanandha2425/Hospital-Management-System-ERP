<?php

namespace App\Support;

use Illuminate\Contracts\Support\Arrayable;

/**
 * One place that knows what patient/credential data looks like, used by the
 * log redaction processor and the audit metadata guard.
 */
final class SensitiveData
{
    public const REDACTED = '[REDACTED]';

    /**
     * A key is sensitive when any of its snake_case segments is one of these
     * (so `first_name`, `patientName`, `guardian_mobile`, `remember_token` all match).
     */
    private const KEY_SEGMENTS = [
        'name', 'mobile', 'phone', 'email', 'dob', 'birth', 'address',
        'aadhaar', 'aadhar', 'abha', 'notes', 'note', 'diagnosis',
        'complaint', 'password', 'token', 'secret',
    ];

    /** Keys that would match a segment above but are known to be safe. */
    private const SAFE_KEYS = ['ip_address'];

    private const EMAIL = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';

    // 12 digits, optionally grouped 4-4-4 (Aadhaar-like). Checked after mobile so +91 numbers stay [MOBILE].
    private const AADHAAR = '/(?<!\d)\d{4}[ \-]?\d{4}[ \-]?\d{4}(?!\d)/';

    // Indian mobile: 10 digits starting 6-9, optional +91 / 91 / 0 prefix.
    private const MOBILE = '/(?<![\d+])(?:(?:\+|00)?91[ \-]?|0)?[6-9]\d{4}[ \-]?\d{5}(?!\d)/';

    public static function isSensitiveKey(int|string $key): bool
    {
        if (is_int($key)) {
            return false;
        }

        $normalized = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key));
        $normalized = (string) preg_replace('/[^a-z0-9]+/', '_', $normalized);

        if (in_array(trim($normalized, '_'), self::SAFE_KEYS, true)) {
            return false;
        }

        foreach (explode('_', $normalized) as $segment) {
            if (in_array($segment, self::KEY_SEGMENTS, true)) {
                return true;
            }
        }

        return false;
    }

    /** Mask emails, Aadhaar-like numbers and Indian mobile numbers in free text. */
    public static function maskText(string $text): string
    {
        $text = (string) preg_replace(self::EMAIL, '[EMAIL]', $text);
        $text = (string) preg_replace(self::MOBILE, '[MOBILE]', $text);

        return (string) preg_replace(self::AADHAAR, '[AADHAAR]', $text);
    }

    public static function containsPattern(string $text): bool
    {
        return self::maskText($text) !== $text;
    }

    /**
     * Recursively scrub an array: values under sensitive keys are replaced,
     * every other string is pattern-masked.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($value instanceof \Throwable) {
                continue; // handled by the log processor (message masking)
            }

            if (! is_array($value) && $value instanceof Arrayable) {
                $value = $value->toArray(); // e.g. an Eloquent model passed as context
            } elseif ($value instanceof \JsonSerializable) {
                $value = json_decode((string) json_encode($value), true);
            }

            if (self::isSensitiveKey($key)) {
                $data[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $data[$key] = self::scrub($value);
            } elseif (is_string($value)) {
                $data[$key] = self::maskText($value);
            }
        }

        return $data;
    }
}
