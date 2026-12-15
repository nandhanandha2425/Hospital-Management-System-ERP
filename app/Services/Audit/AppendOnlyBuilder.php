<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;

/**
 * Eloquent builder for audit_logs that refuses every write. Rows are inserted
 * only by AuditLogger (through the query builder, inside the chain lock).
 *
 * @extends Builder<AuditLog>
 */
final class AppendOnlyBuilder extends Builder
{
    private const BLOCKED_PASSTHRU = [
        'insert', 'insertgetid', 'insertorignore', 'insertusing', 'insertorignoreusing',
        'truncate', 'updateorinsert', 'updatefrom', 'incrementeach', 'decrementeach',
    ];

    public function update(array $values)
    {
        throw AppendOnlyViolation::for('update');
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw AppendOnlyViolation::for('upsert');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw AppendOnlyViolation::for('increment');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw AppendOnlyViolation::for('decrement');
    }

    public function touch($column = null)
    {
        throw AppendOnlyViolation::for('touch');
    }

    public function delete()
    {
        throw AppendOnlyViolation::for('delete');
    }

    public function forceDelete()
    {
        throw AppendOnlyViolation::for('forceDelete');
    }

    public function create(array $attributes = [])
    {
        throw AppendOnlyViolation::for('create');
    }

    public function forceCreate(array $attributes)
    {
        throw AppendOnlyViolation::for('create');
    }

    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), self::BLOCKED_PASSTHRU, true)) {
            throw AppendOnlyViolation::for($method);
        }

        return parent::__call($method, $parameters);
    }
}
