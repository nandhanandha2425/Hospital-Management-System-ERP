<?php

namespace App\Models;

use App\Services\Audit\AppendOnlyBuilder;
use App\Services\Audit\AppendOnlyViolation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Read-only view of the hash-chained audit trail.
 *
 * Write with audit()->record(...) / Audit::record(...). Every Eloquent write
 * path (save, update, delete, truncate, mass update/insert) throws
 * AppendOnlyViolation. There are deliberately no mutators.
 *
 * @property int $id
 * @property CarbonImmutable $occurred_at
 * @property int|null $user_id
 * @property int|null $branch_id
 * @property string $action
 * @property string|null $entity_type
 * @property string|null $entity_id
 * @property string|null $reason
 * @property string|null $ip
 * @property string|null $user_agent_hash
 * @property array<string, mixed>|null $metadata
 * @property string $prev_hash
 * @property string $hash
 */
final class AuditLog extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'user_id' => 'integer',
            'branch_id' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function getConnectionName()
    {
        return parent::getConnectionName() ?? config('audit.connection');
    }

    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        return new AppendOnlyBuilder($query);
    }

    public function save(array $options = []): bool
    {
        throw AppendOnlyViolation::for($this->exists ? 'update' : 'save');
    }

    public function update(array $attributes = [], array $options = []): bool
    {
        throw AppendOnlyViolation::for('update');
    }

    public function delete(): ?bool
    {
        throw AppendOnlyViolation::for('delete');
    }

    public function forceDelete(): ?bool
    {
        throw AppendOnlyViolation::for('forceDelete');
    }

    public function touch($attribute = null): bool
    {
        throw AppendOnlyViolation::for('touch');
    }

    public static function destroy($ids): int
    {
        throw AppendOnlyViolation::for('destroy');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
