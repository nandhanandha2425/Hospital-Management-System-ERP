<?php

namespace App\Services\Audit;

/**
 * hash = sha256(prev_hash . canonical_json(row fields)).
 *
 * Every field is normalised to string|null and keys are sorted, so the same
 * row hashes identically whether it is read back from SQLite, MySQL or
 * MariaDB (drivers differ on returning ints vs strings).
 */
final class AuditHasher
{
    /** Columns covered by the hash (everything except id and hash itself). */
    public const FIELDS = [
        'occurred_at', 'user_id', 'branch_id', 'action', 'entity_type', 'entity_id',
        'reason', 'ip', 'user_agent_hash', 'metadata', 'prev_hash',
    ];

    /**
     * @param  array<string, mixed>|object  $row
     */
    public static function canonicalJson(array|object $row): string
    {
        $row = (array) $row;
        $fields = [];

        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? null;
            $fields[$field] = $value === null ? null : (string) $value;
        }

        ksort($fields);

        return json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>|object  $row
     */
    public static function hash(array|object $row): string
    {
        $row = (array) $row;

        return hash('sha256', ((string) ($row['prev_hash'] ?? '')).self::canonicalJson($row));
    }

    /**
     * Canonical JSON for metadata: recursively key-sorted so equal data always
     * produces the same text.
     *
     * @param  array<array-key, mixed>  $metadata
     */
    public static function encodeMetadata(array $metadata): ?string
    {
        if ($metadata === []) {
            return null;
        }

        return json_encode(self::sortRecursive($metadata), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function sortRecursive(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sortRecursive($value);
            }
        }

        return $data;
    }
}
