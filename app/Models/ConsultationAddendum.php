<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Exceptions\ImmutableRecordException;
use Carbon\CarbonImmutable;
use Database\Factories\ConsultationAddendumFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dated correction or clarification added to a signed consultation.
 * Append-only: Eloquent updates and deletes throw ImmutableRecordException,
 * and there is no `updated_at` column. Raw query-builder writes bypass the
 * guard, so do not use them on this table. `body` is clinical text: keep it
 * out of logs and audit metadata.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $consultation_id
 * @property int $author_id
 * @property string $body
 * @property CarbonImmutable|null $created_at
 */
class ConsultationAddendum extends Model
{
    /** @use HasFactory<ConsultationAddendumFactory> */
    use BelongsToBranch, HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'consultation_addenda';

    protected $fillable = ['branch_id', 'consultation_id', 'author_id', 'body'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw ImmutableRecordException::addendum('update'));
        static::deleting(fn () => throw ImmutableRecordException::addendum('delete'));
    }

    /** @return BelongsTo<Consultation, $this> */
    public function consultation(): BelongsTo
    {
        return $this->belongsTo(Consultation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
