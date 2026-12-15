<?php

namespace App\Services\Audit;

use App\Support\SensitiveData;

/**
 * Metadata may only hold identifiers, flags, counts and field NAMES.
 * Anything that looks like patient data or a credential is rejected loudly
 * (an exception during development beats PII in an immutable table).
 */
final class MetadataGuard
{
    private const SAFE_STRING = '/^[A-Za-z0-9_.:\/#\-]{0,128}$/';

    private const MAX_DEPTH = 3;

    /**
     * @param  array<array-key, mixed>  $metadata
     */
    public static function assertSafe(array $metadata, string $path = '', int $depth = 0): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidAuditEntry("Audit metadata is nested too deeply at '{$path}'.");
        }

        foreach ($metadata as $key => $value) {
            $keyPath = ltrim($path.'.'.$key, '.');

            $hashField = is_string($key) && str_ends_with($key, '_hash');
            if (! $hashField && is_string($key) && SensitiveData::isSensitiveKey($key)) {
                throw new InvalidAuditEntry("Audit metadata key '{$keyPath}' looks like personal data. Store IDs or field names only.");
            }

            if (is_array($value)) {
                self::assertSafe($value, $keyPath, $depth + 1);

                continue;
            }

            if ($value === null || is_int($value) || is_bool($value) || is_float($value)) {
                continue;
            }

            if (! is_string($value)) {
                throw new InvalidAuditEntry("Audit metadata '{$keyPath}' must be a scalar, got ".get_debug_type($value).'.');
            }

            if ($hashField && preg_match('/\A[a-f0-9]{64}\z/', $value)) {
                continue;
            }

            if (! preg_match(self::SAFE_STRING, $value) || SensitiveData::containsPattern($value)) {
                throw new InvalidAuditEntry("Audit metadata '{$keyPath}' must be an identifier or field name, not free text.");
            }
        }
    }
}
